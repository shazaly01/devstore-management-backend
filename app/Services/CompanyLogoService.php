<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CompanyLogoService
{
    private const STORAGE_DISK = 'local';
    private const STORAGE_DIRECTORY = 'branding';
    private const MAX_OUTPUT_WIDTH = 1800;
    private const MAX_OUTPUT_HEIGHT = 900;

    /**
     * معالجة صورة الشعار وإعادة رسمها لتجريدها من أي بيانات وصفية أو أكواد خبيثة وحفظها بأمان.
     */
    public function upload(UploadedFile $file): string
    {
        if (! extension_loaded('gd')) {
            throw new RuntimeException('إضافة معالجة الصور (PHP GD) غير مفعلة على الخادم.');
        }

        $cleanPngBinary = $this->reencodeToCleanPng($file);

        $oldPath = Setting::get('company_logo');
        $newFilename = 'company_logo_' . time() . '_' . Str::lower(Str::random(6)) . '.png';
        $newRelativePath = self::STORAGE_DIRECTORY . '/' . $newFilename;

        $stored = Storage::disk(self::STORAGE_DISK)->put($newRelativePath, $cleanPngBinary);

        if (! $stored) {
            throw new RuntimeException('تعذر حفظ ملف الشعار المعالج على قرص التخزين.');
        }

        Setting::set('company_logo', $newRelativePath);

        if (is_string($oldPath) && $oldPath !== '' && $oldPath !== $newRelativePath) {
            $this->deleteFileIfSafe($oldPath);
        }

        return $newRelativePath;
    }

    /**
     * حذف شعار الشركة الحالي وإعادة الإعداد إلى القيمة الفارغة.
     */
    public function delete(): void
    {
        $currentPath = Setting::get('company_logo');

        Setting::set('company_logo', null);

        if (is_string($currentPath) && $currentPath !== '') {
            $this->deleteFileIfSafe($currentPath);
        }
    }

    /**
     * إرجاع المسار الفيزيائي الكامل للشعار الحالي إن وجد (متوافق مع ويندوز ولينكس).
     */
    public function getAbsolutePath(): ?string
    {
        $relativePath = Setting::get('company_logo');

        if (! is_string($relativePath) || ! $this->isSafeRelativePath($relativePath)) {
            return null;
        }

        $disk = Storage::disk(self::STORAGE_DISK);

        if (! $disk->exists($relativePath)) {
            return null;
        }

        return $disk->path($relativePath);
    }

    /**
     * قراءة بكسلات الصورة وإعادة بنائها كصورة PNG نظيفة تماماً مع الحفاظ على الشفافية وتناسب الأبعاد.
     */
    private function reencodeToCleanPng(UploadedFile $file): string
    {
        $rawContent = @file_get_contents($file->getRealPath());

        if ($rawContent === false || $rawContent === '') {
            throw ValidationException::withMessages([
                'logo' => ['تعذر قراءة محتوى الصورة المرفوعة.'],
            ]);
        }

        $sourceImage = @imagecreatefromstring($rawContent);

        if ($sourceImage === false) {
            throw ValidationException::withMessages([
                'logo' => ['الملف المرفوع تالف أو ليس صورة نقطية صالحة.'],
            ]);
        }

        $origWidth = imagesx($sourceImage);
        $origHeight = imagesy($sourceImage);

        if ($origWidth <= 0 || $origHeight <= 0) {
            imagedestroy($sourceImage);
            throw ValidationException::withMessages([
                'logo' => ['أبعاد الصورة المرفوعة غير صالحة.'],
            ]);
        }

        [$targetWidth, $targetHeight] = $this->calculateTargetDimensions($origWidth, $origHeight);

        $cleanCanvas = imagecreatetruecolor($targetWidth, $targetHeight);

        if ($cleanCanvas === false) {
            imagedestroy($sourceImage);
            throw new RuntimeException('فشل في تهيئة مساحة معالجة الصورة في الذاكرة.');
        }

        // الحفاظ على الخلفية الشفافة لشعارات PNG/WEBP ومنع تحولها للون الأسود
        imagealphablending($cleanCanvas, false);
        imagesavealpha($cleanCanvas, true);
        $transparentColor = imagecolorallocatealpha($cleanCanvas, 0, 0, 0, 127);
        imagefill($cleanCanvas, 0, 0, $transparentColor);

        imagecopyresampled(
            $cleanCanvas,
            $sourceImage,
            0,
            0,
            0,
            0,
            $targetWidth,
            $targetHeight,
            $origWidth,
            $origHeight
        );

        ob_start();
        $encoded = imagepng($cleanCanvas, null, 6);
        $pngData = ob_get_clean();

        imagedestroy($sourceImage);
        imagedestroy($cleanCanvas);

        if (! $encoded || $pngData === false || $pngData === '') {
            throw new RuntimeException('فشل في ترميز الصورة النظيفة النهائية.');
        }

        return $pngData;
    }

    /**
     * حساب الأبعاد المناسبة للطباعة مع الحفاظ على نسبة العرض إلى الارتفاع.
     *
     * @return array{0: int, 1: int}
     */
    private function calculateTargetDimensions(int $width, int $height): array
    {
        if ($width <= self::MAX_OUTPUT_WIDTH && $height <= self::MAX_OUTPUT_HEIGHT) {
            return [$width, $height];
        }

        $ratio = min(self::MAX_OUTPUT_WIDTH / $width, self::MAX_OUTPUT_HEIGHT / $height);

        return [
            max(1, (int) round($width * $ratio)),
            max(1, (int) round($height * $ratio)),
        ];
    }

    /**
     * التحقق من أن المسار يقع حصراً داخل مجلد الشعارات المعتمد لمنع أي اختراق للمسارات.
     */
    private function isSafeRelativePath(string $path): bool
    {
        if (str_contains($path, '..') || str_contains($path, '\\')) {
            return false;
        }

        return str_starts_with($path, self::STORAGE_DIRECTORY . '/');
    }

    /**
     * حذف ملف قديم بأمان بعد التحقق من مساره.
     */
    private function deleteFileIfSafe(string $path): void
    {
        if ($this->isSafeRelativePath($path)) {
            Storage::disk(self::STORAGE_DISK)->delete($path);
        }
    }
}