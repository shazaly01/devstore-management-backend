<?php

namespace App\Services\WhatsAppGateway\Contracts;

use App\Models\WhatsAppGatewaySession;
use App\Services\WhatsAppGateway\DTOs\IncomingWhatsAppMessage;

interface WhatsAppDriverInterface
{
    /**
     * تحليل حمولة الـ Webhook القادمة من مزود الواتساب إلى رسالة موحدة.
     * يعيد null للأحداث التي يجب تجاهلها (مجموعات، حالات، acks، رسائل فارغة أو صادرة).
     *
     * @param  array<string, mixed>  $payload
     */
    public function parseIncoming(array $payload): ?IncomingWhatsAppMessage;

    /**
     * محاولة تحويل معرف الخصوصية (@lid) إلى رقم هاتف دولي عبر API المزود.
     */
    public function resolvePhoneFromLid(WhatsAppGatewaySession $session, string $lid): ?string;

    /**
     * إرسال رسالة نصية عبر جلسة الواتساب مع خيار محاكاة الكتابة البشرية.
     */
    public function sendMessage(
        WhatsAppGatewaySession $session,
        string $recipient,
        string $text,
        bool $simulateTyping = true
    ): bool;

    /**
     * إظهار مؤشر "يكتب..." للمرسل فور استلام رسالته (أفضل جهد: لا يرمي استثناءات).
     */
    public function startTyping(WhatsAppGatewaySession $session, string $recipient): void;

    /**
     * تحميل محتوى الوسائط (صوت/صورة/مستند) لرسالة واردة من API المزود.
     *
     * @return array{contents: string, mime_type: string, filename: string}|null
     */
    public function downloadMedia(WhatsAppGatewaySession $session, IncomingWhatsAppMessage $message): ?array;

    /**
     * فحص حالة اتصال الجلسة لدى المزود.
     *
     * @return array{connected: bool, status: string, raw: array<string, mixed>}
     */
    public function checkConnection(WhatsAppGatewaySession $session): array;
}
