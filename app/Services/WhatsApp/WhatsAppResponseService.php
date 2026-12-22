<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class WhatsAppResponseService
{
    /**
     * إرسال الرد النصي إلى البوابة المركزية للواتساب مع تقسيم الرسائل الطويلة تلقائياً
     * لتفادي رفض البوابة عند تجاوز حد 4096 حرفاً.
     */
    public function sendTextMessage(
        string $recipientPhone,
        string $messageText,
        string $replyTo = '',
        string $idempotencyKey = ''
    ): bool {
        $gatewayUrl    = rtrim((string) config('services.whatsapp_client.gateway_url', ''), '/');
        $tenantCode    = trim((string) config('services.whatsapp_client.tenant_code', ''));
        $gatewaySecret = (string) config('services.whatsapp_client.gateway_secret', '');

        if ($gatewayUrl === '' || $tenantCode === '' || $gatewaySecret === '') {
            Log::error('❌ [WA-Client] إعدادات البوابة المركزية ناقصة في services.php أو .env (WHATSAPP_GATEWAY_URL / WHATSAPP_TENANT_CODE / WHATSAPP_GATEWAY_SECRET).');
            return false;
        }

        $formatter = app(WhatsAppMessageFormatter::class);
        $parts     = $formatter->splitMessage($formatter->rtlSafe($messageText));
        if (empty($parts)) {
            return false;
        }

        $totalParts = count($parts);
        $allSent    = true;

        foreach ($parts as $index => $partText) {
            $partKey = ($idempotencyKey !== '' && $totalParts > 1)
                ? "{$idempotencyKey}_p" . ($index + 1)
                : $idempotencyKey;

            $sent = $this->dispatchSingleMessage(
                $gatewayUrl,
                $tenantCode,
                $gatewaySecret,
                $recipientPhone,
                $partText,
                $replyTo,
                $partKey
            );

            if (!$sent) {
                $allSent = false;
            }
        }

        return $allSent;
    }

    protected function dispatchSingleMessage(
        string $gatewayUrl,
        string $tenantCode,
        string $gatewaySecret,
        string $recipientPhone,
        string $messageText,
        string $replyTo,
        string $idempotencyKey
    ): bool {
        $payload = [
            'phone'   => $recipientPhone,
            'message' => $messageText,
        ];

        if ($replyTo !== '') {
            $payload['reply_to'] = $replyTo;
        }

        if ($idempotencyKey !== '') {
            $payload['idempotency_key'] = $idempotencyKey;
        }

        try {
            $response = Http::withHeaders([
                'X-Tenant-Code'    => $tenantCode,
                'X-Gateway-Secret' => $gatewaySecret,
            ])
                ->acceptJson()
                ->timeout(10)
                ->post($gatewayUrl, $payload);

            if ($response->successful()) {
                return true;
            }

            Log::error('❌ [WA-Client] فشل تسليم الرد للبوابة المركزية للواتساب', [
                'status' => $response->status(),
                'body'   => mb_substr($response->body(), 0, 500),
                'phone'  => $recipientPhone,
            ]);
        } catch (Throwable $e) {
            Log::error('❌ [WA-Client] استثناء أثناء الاتصال بالبوابة المركزية: ' . $e->getMessage(), [
                'phone' => $recipientPhone,
            ]);
        }

        return false;
    }
}
