<?php

namespace App\Jobs;

use App\Models\WhatsAppGatewaySession;
use App\Models\WhatsAppGatewayTenant;
use App\Services\WhatsAppGateway\DTOs\IncomingWhatsAppMessage;
use App\Services\WhatsAppGateway\GatewayMediaStoreService;
use App\Services\WhatsAppGateway\WhatsAppDriverFactory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ForwardWhatsAppMessageToTenantJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * محاولة واحدة فقط لمنع تكرار معالجة الرسالة واستنزاف رصيد الذكاء الاصطناعي لدى العميل.
     */
    public int $tries = 1;

    public int $timeout = 45;

    /**
     * @param  array<string, mixed>|null  $media
     */
    public function __construct(
        public int $tenantId,
        public int $sessionId,
        public string $sessionName,
        public string $senderPhone,
        public string $replyTo,
        public string $messageText,
        public string $messageId,
        public ?array $media = null,
    ) {}

    public function handle(
        ?WhatsAppDriverFactory $driverFactory = null,
        ?GatewayMediaStoreService $mediaStore = null
    ): void {
        $tenant = WhatsAppGatewayTenant::query()->active()->find($this->tenantId);

        if ($tenant === null) {
            Log::warning('⚠️ [WA-GW] تعذر التوجيه: الشركة غير موجودة أو موقفة', [
                'tenant_id'  => $this->tenantId,
                'message_id' => $this->messageId,
            ]);
            return;
        }

        // مؤشر "يكتب..." فوراً أثناء تنزيل الوسائط ومعالجة الذكاء الاصطناعي لدى العميل
        SendGatewayTypingIndicatorJob::dispatch(
            $this->sessionId,
            $this->replyTo !== '' ? $this->replyTo : $this->senderPhone
        );

        $forwardedMedia = null;
        $mediaToken     = null;
        if ($this->media !== null) {
            $driverFactory ??= app(WhatsAppDriverFactory::class);
            $mediaStore    ??= app(GatewayMediaStoreService::class);

            $prepared = $this->prepareOneTimeMedia($tenant, $driverFactory, $mediaStore);
            if (isset($prepared['error'])) {
                $errorMsg = match ($prepared['error']) {
                    'file_too_large'   => '⚠️ حجم الملف المرسل أكبر من الحد المسموح به. يرجى إرسال ملف أصغر.',
                    'unsupported_type' => '⚠️ نوع الملف المرسل غير مدعوم. الأنواع المدعومة: صوت، صورة، PDF، Word (.docx)، Excel (.xlsx)، CSV.',
                    default            => '⚠️ تعذر تحميل الملف المرفق من الواتساب حالياً. يرجى إعادة إرساله أو كتابة الطلب نصاً.',
                };

                SendGatewayWhatsAppMessageJob::dispatch(
                    $this->sessionId,
                    $this->replyTo !== '' ? $this->replyTo : $this->senderPhone,
                    $errorMsg,
                    false
                );

                return;
            }

            $mediaToken     = $prepared['_token'] ?? null;
            unset($prepared['_token']);
            $forwardedMedia = $prepared;
        }

        try {
            $body = [
                'event'        => 'message',
                'message_id'   => $this->messageId,
                'sender_phone' => $this->senderPhone,
                'reply_to'     => $this->replyTo,
                'message'      => $this->messageText,
                'session'      => $this->sessionName,
            ];

            if ($forwardedMedia !== null) {
                $body['media'] = $forwardedMedia;
            }

            $response = Http::withHeaders([
                'X-Tenant-Code'    => $tenant->code,
                'X-Gateway-Secret' => $tenant->webhook_secret,
            ])
                ->acceptJson()
                ->timeout(12)
                ->post($tenant->webhook_url, $body);

            if ($response->successful()) {
                return;
            }

            Log::error('❌ [WA-GW] فشل توجيه الرسالة لخادم العميل', [
                'tenant_code' => $tenant->code,
                'webhook_url' => $tenant->webhook_url,
                'status'      => $response->status(),
                'body'        => mb_substr($response->body(), 0, 500),
                'message_id'  => $this->messageId,
            ]);
        } catch (Throwable $e) {
            Log::error('❌ [WA-GW] استثناء أثناء توجيه الرسالة لخادم العميل', [
                'tenant_code' => $tenant->code,
                'webhook_url' => $tenant->webhook_url,
                'message_id'  => $this->messageId,
                'error'       => $e->getMessage(),
            ]);
        }

        if ($mediaToken !== null && $mediaStore !== null) {
            $mediaStore->discard($mediaToken);
        }

        SendGatewayWhatsAppMessageJob::dispatch(
            $this->sessionId,
            $this->replyTo !== '' ? $this->replyTo : $this->senderPhone,
            "⚠️ عذراً، خادم نظام ({$tenant->name}) غير متاح حالياً. يرجى المحاولة بعد قليل.",
            false
        );
    }

    /**
     * تنزيل الوسائط من جلسة الواتساب وحفظها مؤقتاً وإصدار رابط تنزيل لمرة واحدة مرتبط بالشركة.
     *
     * @return array<string, mixed>
     */
    protected function prepareOneTimeMedia(
        WhatsAppGatewayTenant $tenant,
        WhatsAppDriverFactory $driverFactory,
        GatewayMediaStoreService $mediaStore
    ): array {
        $session = WhatsAppGatewaySession::query()->active()->find($this->sessionId);
        if ($session === null || !is_array($this->media)) {
            return ['error' => 'download_failed'];
        }

        $incoming = new IncomingWhatsAppMessage(
            messageId: $this->messageId,
            rawFrom: $this->senderPhone,
            replyTo: $this->replyTo,
            phoneHint: $this->senderPhone,
            lid: null,
            text: $this->messageText,
            isGroup: false,
            fromMe: false,
            media: $this->media,
        );

        $driver     = $driverFactory->forSession($session);
        $downloaded = $driver->downloadMedia($session, $incoming);

        if ($downloaded === null || empty($downloaded['contents'])) {
            return ['error' => 'download_failed'];
        }

        $rawMime  = (string) ($downloaded['mime_type'] ?: ($this->media['mime_type'] ?? ''));
        $filename = (string) ($downloaded['filename'] ?: ($this->media['filename'] ?? ''));

        $stored = $mediaStore->storeTemporary(
            $tenant->id,
            $downloaded['contents'],
            $rawMime,
            $filename
        );

        if (isset($stored['error'])) {
            return $stored;
        }

        return [
            '_token'       => $stored['token'],
            'download_url' => route('whatsapp_gateway.media', ['token' => $stored['token']]),
            'category'     => $stored['category'],
            'mime_type'    => $stored['mime_type'],
            'filename'     => $stored['filename'],
            'size'         => $stored['size'],
        ];
    }
}
