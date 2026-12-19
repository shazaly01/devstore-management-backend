<?php

namespace App\Services\WhatsAppGateway;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class GatewayMediaStoreService
{
    public const TMP_DIR = 'wa_gateway_tmp';
    public const DISK    = 'local';

    /**
     * @var array<string, string>
     */
    protected const ALLOWED_AUDIO_MIMES = [
        'audio/ogg'   => 'ogg',
        'audio/opus'  => 'ogg',
        'audio/mpeg'  => 'mp3',
        'audio/mp3'   => 'mp3',
        'audio/wav'   => 'wav',
        'audio/x-wav' => 'wav',
        'audio/mp4'   => 'm4a',
        'audio/x-m4a' => 'm4a',
        'audio/aac'   => 'aac',
        'audio/amr'   => 'amr',
    ];

    /**
     * @var array<string, string>
     */
    protected const ALLOWED_IMAGE_MIMES = [
        'image/jpeg' => 'jpg',
        'image/jpg'  => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * @var array<string, string>
     */
    protected const ALLOWED_DOC_MIMES = [
        'application/pdf'                                                         => 'pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'       => 'xlsx',
        'application/vnd.ms-excel'                                                => 'xls',
        'text/csv'                                                                => 'csv',
        'application/csv'                                                         => 'csv',
        'text/plain'                                                              => 'txt',
    ];

    public function normalizeMime(string $rawMime): string
    {
        return strtolower(trim((string) strtok($rawMime, ';')));
    }

    /**
     * تحديد فئة الوسائط المسموحة أو null إن كانت غير مدعومة.
     */
    public function resolveAllowedCategory(string $rawMime, string $filename = ''): ?string
    {
        $mime = $this->normalizeMime($rawMime);

        if (isset(self::ALLOWED_AUDIO_MIMES[$mime])) {
            return 'audio';
        }

        if (isset(self::ALLOWED_IMAGE_MIMES[$mime])) {
            return 'image';
        }

        if ($mime === 'application/pdf') {
            return 'pdf';
        }

        if (isset(self::ALLOWED_DOC_MIMES[$mime])) {
            return 'document';
        }

        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return match ($ext) {
            'pdf'                        => 'pdf',
            'docx', 'xlsx', 'xls', 'csv', 'txt' => 'document',
            'ogg', 'opus', 'mp3', 'wav', 'm4a', 'aac' => 'audio',
            'jpg', 'jpeg', 'png', 'webp' => 'image',
            default                      => null,
        };
    }

    public function maxBytesForCategory(string $category): int
    {
        $mb = match ($category) {
            'audio' => max(1, (int) config('services.whatsapp_ai.max_audio_mb', 5)),
            'image' => max(1, (int) config('services.whatsapp_ai.max_image_mb', 8)),
            default => max(1, (int) config('services.whatsapp_ai.max_doc_mb', 10)),
        };

        return $mb * 1024 * 1024;
    }

    /**
     * حفظ الملف مؤقتاً وإصدار رمز تنزيل لمرة واحدة (One-Time Token) مرتبط بالشركة.
     *
     * @return array{token: string, category: string, mime_type: string, filename: string, size: int}|array{error: string}
     */
    public function storeTemporary(
        int $tenantId,
        string $contents,
        string $rawMime,
        string $filename = ''
    ): array {
        $category = $this->resolveAllowedCategory($rawMime, $filename);
        if ($category === null) {
            return ['error' => 'unsupported_type'];
        }

        $size = strlen($contents);
        if ($size === 0) {
            return ['error' => 'empty_media'];
        }

        $maxBytes = $this->maxBytesForCategory($category);
        if ($size > $maxBytes) {
            return ['error' => 'file_too_large'];
        }

        $cleanMime = $this->normalizeMime($rawMime);
        if ($cleanMime === '' || $cleanMime === 'application/octet-stream') {
            $cleanMime = $this->guessMimeFromFilename($filename, $category);
        }

        $ext       = $this->resolveExtension($cleanMime, $filename);
        $safeName  = $this->sanitizeFilename($filename, "media.{$ext}");
        $token     = Str::random(48);
        $diskPath  = self::TMP_DIR . '/' . Str::uuid()->toString() . '.' . $ext;
        $ttlSecs   = max(60, (int) config('services.whatsapp_ai.media_ttl_secs', 180));

        $stored = Storage::disk(self::DISK)->put($diskPath, $contents);
        if (!$stored) {
            Log::error('❌ [WA-GW-Media] تعذر حفظ الملف المؤقت على القرص.');
            return ['error' => 'storage_failed'];
        }

        Cache::put($this->cacheKey($token), [
            'tenant_id' => $tenantId,
            'disk_path' => $diskPath,
            'category'  => $category,
            'mime_type' => $cleanMime,
            'filename'  => $safeName,
            'size'      => $size,
        ], $ttlSecs);

        // تنظيف تلقائي خفيف للملفات المهجورة مرة كل 15 دقيقة دون الحاجة لـ Cron
        $this->purgeExpiredFilesIfDue();

        return [
            'token'     => $token,
            'category'  => $category,
            'mime_type' => $cleanMime,
            'filename'  => $safeName,
            'size'      => $size,
        ];
    }

    /**
     * التحقق من ملكية الشركة للرمز ثم قراءة وحذف الملف ذرياً لمرة واحدة فقط.
     *
     * @return array{contents: string, mime_type: string, filename: string, category: string}|null
     */
    public function consumeForTenant(string $token, int $tenantId): ?array
    {
        $key  = $this->cacheKey($token);
        $meta = Cache::get($key);

        if (!is_array($meta) || (int) ($meta['tenant_id'] ?? 0) !== $tenantId) {
            return null;
        }

        // سحب ذري يمنع إعادة استخدام نفس الرابط مرتين
        $pulled = Cache::pull($key);
        if (!is_array($pulled) || (int) ($pulled['tenant_id'] ?? 0) !== $tenantId) {
            return null;
        }

        $diskPath = (string) ($pulled['disk_path'] ?? '');
        if ($diskPath === '') {
            return null;
        }

        try {
            if (!Storage::disk(self::DISK)->exists($diskPath)) {
                return null;
            }

            $contents = Storage::disk(self::DISK)->get($diskPath);
            if (!is_string($contents) || $contents === '') {
                return null;
            }

            return [
                'contents'  => $contents,
                'mime_type' => (string) ($pulled['mime_type'] ?? 'application/octet-stream'),
                'filename'  => (string) ($pulled['filename'] ?? 'media'),
                'category'  => (string) ($pulled['category'] ?? 'document'),
            ];
        } catch (Throwable $e) {
            Log::warning('⚠️ [WA-GW-Media] فشل قراءة الملف المؤقت', [
                'error' => $e->getMessage(),
            ]);

            return null;
        } finally {
            Storage::disk(self::DISK)->delete($diskPath);
        }
    }

    /**
     * حذف فوري للرمز والملف المؤقت عند فشل تسليم الطلب لخادم العميل.
     */
    public function discard(string $token): void
    {
        if ($token === '') {
            return;
        }

        $pulled = Cache::pull($this->cacheKey($token));
        if (is_array($pulled) && !empty($pulled['disk_path'])) {
            Storage::disk(self::DISK)->delete((string) $pulled['disk_path']);
        }
    }

    /**
     * حذف الملفات المؤقتة المهجورة الأقدم من المهلة المحددة (افتراضياً 15 دقيقة).
     */
    public function purgeExpiredFiles(int $maxAgeSeconds = 900): int
    {
        $deleted = 0;
        $cutoff  = time() - max(60, $maxAgeSeconds);
        $disk    = Storage::disk(self::DISK);

        try {
            if (!$disk->exists(self::TMP_DIR)) {
                return 0;
            }

            foreach ($disk->files(self::TMP_DIR) as $file) {
                if ($disk->lastModified($file) < $cutoff) {
                    if ($disk->delete($file)) {
                        $deleted++;
                    }
                }
            }
        } catch (Throwable $e) {
            Log::warning('⚠️ [WA-GW-Media] تعذر تنظيف الملفات المؤقتة المهجورة', [
                'error' => $e->getMessage(),
            ]);
        }

        return $deleted;
    }

    protected function purgeExpiredFilesIfDue(): void
    {
        if (Cache::add('wa_gw_media_purge_lock', true, 900)) {
            $this->purgeExpiredFiles(900);
        }
    }

    protected function resolveExtension(string $mime, string $filename): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($ext !== '' && preg_match('/^[a-z0-9]{2,5}$/', $ext)) {
            return $ext;
        }

        return self::ALLOWED_AUDIO_MIMES[$mime]
            ?? self::ALLOWED_IMAGE_MIMES[$mime]
            ?? self::ALLOWED_DOC_MIMES[$mime]
            ?? 'bin';
    }

    protected function guessMimeFromFilename(string $filename, string $category): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return match ($ext) {
            'pdf'  => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls'  => 'application/vnd.ms-excel',
            'csv'  => 'text/csv',
            'txt'  => 'text/plain',
            'ogg', 'opus' => 'audio/ogg',
            'mp3'  => 'audio/mpeg',
            'wav'  => 'audio/wav',
            'm4a'  => 'audio/mp4',
            'jpg', 'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'webp' => 'image/webp',
            default => match ($category) {
                'audio' => 'audio/ogg',
                'image' => 'image/jpeg',
                'pdf'   => 'application/pdf',
                default => 'application/octet-stream',
            },
        };
    }

    protected function sanitizeFilename(string $filename, string $fallback): string
    {
        $base = trim(basename($filename));
        if ($base === '') {
            return $fallback;
        }

        return mb_substr((string) preg_replace('/[^\p{L}\p{N}._\- ]/u', '_', $base), 0, 120);
    }

    protected function cacheKey(string $token): string
    {
        return 'wa_gw_media:' . hash('sha256', $token);
    }
}
