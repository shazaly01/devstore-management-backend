<?php

namespace App\Services\WhatsApp\AI\Contracts;

interface WhatsAppAiProviderInterface
{
    /**
     * اسم المزود للتسجيل والتشخيص.
     */
    public function getName(): string;

    /**
     * هل يدعم المزود الوسائط المتعددة مباشرة (صوت، صور، PDF)؟
     */
    public function supportsMedia(): bool;

    /**
     * هل مفاتيح الاتصال الخاصة بالمزود مهيأة في الإعدادات؟
     */
    public function isConfigured(): bool;

    /**
     * تحليل النص أو الوسائط وإرجاع JSON مصفوفي مطابق لقالب النيات.
     *
     * @param  array{path?: string, mime_type: string, category: string, filename?: string, contents?: string}|null  $media
     * @return array<string, mixed>|null
     */
    public function parse(
        string $systemPrompt,
        string $userPayload,
        ?array $media = null,
        int $maxTokens = 900
    ): ?array;
}
