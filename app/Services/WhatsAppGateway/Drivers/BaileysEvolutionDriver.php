<?php

namespace App\Services\WhatsAppGateway\Drivers;

use App\Models\WhatsAppGatewaySession;
use App\Services\WhatsAppGateway\Contracts\WhatsAppDriverInterface;
use App\Services\WhatsAppGateway\DTOs\IncomingWhatsAppMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class BaileysEvolutionDriver implements WhatsAppDriverInterface
{
    /**
     * {@inheritdoc}
     */
    public function parseIncoming(array $payload): ?IncomingWhatsAppMessage
    {
        $event = strtolower((string) ($payload['event'] ?? ''));

        if ($event !== '' && !in_array($event, ['messages.upsert', 'messages_upsert'], true)) {
            return null;
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $key  = is_array($data['key'] ?? null) ? $data['key'] : [];

        if (filter_var($key['fromMe'] ?? $data['fromMe'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $rawFrom = trim((string) ($key['remoteJid'] ?? $data['remoteJid'] ?? ''));
        if ($rawFrom === '' || $this->isIgnoredJid($rawFrom)) {
            return null;
        }

        $messageNode = is_array($data['message'] ?? null) ? $data['message'] : [];
        $text = trim((string) (
            $messageNode['conversation']
            ?? data_get($messageNode, 'extendedTextMessage.text')
            ?? ''
        ));

        if ($text === '' || str_starts_with($text, "\u{200B}")) {
            return null;
        }

        $lid = str_contains($rawFrom, '@lid') ? $rawFrom : null;

        $remoteJidAlt = trim((string) ($key['remoteJidAlt'] ?? $key['participantAlt'] ?? ''));
        $phoneHint    = null;

        if ($remoteJidAlt !== '' && !str_contains($remoteJidAlt, '@lid')) {
            $digits = $this->cleanDigits($remoteJidAlt);
            if (strlen($digits) >= 8) {
                $phoneHint = $digits;
            }
        } elseif (!str_contains($rawFrom, '@lid')) {
            $digits = $this->cleanDigits($rawFrom);
            if (strlen($digits) >= 8) {
                $phoneHint = $digits;
            }
        }

        $replyTo   = $phoneHint ?? $rawFrom;
        $rawId     = trim((string) ($key['id'] ?? $data['id'] ?? ''));
        $timestamp = (string) ($data['messageTimestamp'] ?? $payload['date_time'] ?? '');
        $messageId = $rawId !== '' ? $rawId : md5($rawFrom . '_' . $text . '_' . $timestamp);

        return new IncomingWhatsAppMessage(
            messageId: $messageId,
            rawFrom: $rawFrom,
            replyTo: $replyTo,
            phoneHint: $phoneHint,
            lid: $lid,
            text: $text,
            isGroup: false,
            fromMe: false,
        );
    }

    /**
     * {@inheritdoc}
     */
    public function resolvePhoneFromLid(WhatsAppGatewaySession $session, string $lid): ?string
    {
        // Evolution API v2 يمرر الرقم الحقيقي في remoteJidAlt ضمن حمولة الـ Webhook مباشرة.
        return null;
    }

    /**
     * {@inheritdoc}
     */
    public function sendMessage(
        WhatsAppGatewaySession $session,
        string $recipient,
        string $text,
        bool $simulateTyping = true
    ): bool {
        $baseUrl = rtrim($session->base_url, '/');
        $apiKey  = $session->auth_token;

        if ($baseUrl === '' || $apiKey === '' || $recipient === '' || trim($text) === '') {
            Log::error('❌ [WA-GW][Baileys] إعدادات الجلسة أو بيانات الإرسال ناقصة', [
                'session'   => $session->name,
                'recipient' => $recipient,
            ]);
            return false;
        }

        $number = str_contains($recipient, '@lid') ? $recipient : $this->cleanDigits($recipient);
        if ($number === '') {
            return false;
        }

        $payload = [
            'number' => $number,
            'text'   => $text,
        ];

        if ($simulateTyping) {
            $payload['delay'] = mb_strlen($text) > 300
                ? random_int(3000, 5000)
                : random_int(1500, 3500);
        }

        try {
            $response = Http::withHeaders(['apikey' => $apiKey])
                ->acceptJson()
                ->timeout(20)
                ->post("{$baseUrl}/message/sendText/{$session->name}", $payload);

            if ($response->successful()) {
                return true;
            }

            Log::error('❌ [WA-GW][Baileys] فشل إرسال رسالة الواتساب', [
                'session'   => $session->name,
                'recipient' => $number,
                'status'    => $response->status(),
                'body'      => $response->body(),
            ]);
        } catch (Throwable $e) {
            Log::error('❌ [WA-GW][Baileys] استثناء أثناء إرسال الرسالة', [
                'session'   => $session->name,
                'recipient' => $number,
                'error'     => $e->getMessage(),
            ]);
        }

        return false;
    }

    /**
     * {@inheritdoc}
     */
    public function checkConnection(WhatsAppGatewaySession $session): array
    {
        $baseUrl = rtrim($session->base_url, '/');
        $apiKey  = $session->auth_token;

        if ($baseUrl === '' || $apiKey === '') {
            return [
                'connected' => false,
                'status'    => 'misconfigured',
                'raw'       => [],
            ];
        }

        try {
            $response = Http::withHeaders(['apikey' => $apiKey])
                ->acceptJson()
                ->timeout(8)
                ->get("{$baseUrl}/instance/connectionState/{$session->name}");

            $body = $response->json();
            if (!is_array($body)) {
                $body = ['raw_body' => $response->body()];
            }

            if (!$response->successful()) {
                return [
                    'connected' => false,
                    'status'    => 'http_' . $response->status(),
                    'raw'       => $body,
                ];
            }

            $state     = strtolower((string) (data_get($body, 'instance.state') ?? $body['state'] ?? ''));
            $connected = $state === 'open';

            return [
                'connected' => $connected,
                'status'    => $connected ? 'connected' : ($state !== '' ? $state : 'disconnected'),
                'raw'       => $body,
            ];
        } catch (Throwable $e) {
            return [
                'connected' => false,
                'status'    => 'error',
                'raw'       => ['error' => $e->getMessage()],
            ];
        }
    }

    protected function isIgnoredJid(string $jid): bool
    {
        return str_contains($jid, '@g.us')
            || str_contains($jid, '@newsletter')
            || str_contains($jid, 'broadcast');
    }

    protected function cleanDigits(string $raw): string
    {
        $withoutDomain = (string) strtok($raw, '@');
        $withoutDevice = (string) strtok($withoutDomain, ':');
        $digits        = (string) preg_replace('/[^0-9]/', '', $withoutDevice);

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return $digits;
    }
}
