<?php

namespace App\Services\WhatsAppGateway\Drivers;

use App\Models\WhatsAppGatewaySession;
use App\Services\WhatsAppGateway\Contracts\WhatsAppDriverInterface;
use App\Services\WhatsAppGateway\DTOs\IncomingWhatsAppMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class WppConnectDriver implements WhatsAppDriverInterface
{
    /**
     * {@inheritdoc}
     */
    public function parseIncoming(array $payload): ?IncomingWhatsAppMessage
    {
        $event = strtolower((string) ($payload['event'] ?? ''));

        // قبول أحداث الرسائل الواردة فقط لمنع عاصفة الأحداث (ack, presence, onSelfMessage, onAnyMessage)
        if ($event !== '' && !in_array($event, ['onmessage', 'message'], true)) {
            return null;
        }

        // تجاهل الرسائل غير النصية (حتى لا نمرر base64 thumbnails لـ DeepSeek)
        $messageType = strtolower((string) ($payload['type'] ?? data_get($payload, 'data.type', '')));
        if ($messageType !== '' && !in_array($messageType, ['chat', 'extended_text'], true)) {
            return null;
        }

        $rawFromMe = $payload['fromMe'] ?? data_get($payload, 'data.fromMe') ?? data_get($payload, 'data.key.fromMe') ?? false;
        if (filter_var($rawFromMe, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $rawFrom = $this->stringifyId(
            $payload['from']
                ?? data_get($payload, 'data.from')
                ?? data_get($payload, 'sender.id')
                ?? $payload['chatId']
                ?? data_get($payload, 'data.chatId')
                ?? ''
        );

        $chatId = $this->stringifyId(
            $payload['chatId']
                ?? data_get($payload, 'data.chatId')
                ?? $payload['to']
                ?? ''
        );

        $isGroupFlag = filter_var(
            $payload['isGroupMsg'] ?? $payload['isGroup'] ?? data_get($payload, 'data.isGroup', false),
            FILTER_VALIDATE_BOOLEAN
        );

        if (
            $rawFrom === ''
            || $isGroupFlag
            || $this->isIgnoredJid($rawFrom)
            || ($chatId !== '' && $this->isIgnoredJid($chatId))
        ) {
            return null;
        }

        $rawBody = $payload['body']
            ?? $payload['content']
            ?? data_get($payload, 'data.body')
            ?? data_get($payload, 'data.content')
            ?? '';

        if (is_array($rawBody)) {
            return null;
        }

        $text = trim((string) $rawBody);
        if ($text === '' || str_starts_with($text, "\u{200B}")) {
            return null;
        }

        $lid = null;
        if (str_contains($rawFrom, '@lid')) {
            $lid = $rawFrom;
        } else {
            $senderLid = $this->stringifyId(data_get($payload, 'sender.lid') ?? data_get($payload, 'data.sender.lid') ?? '');
            if ($senderLid !== '' && str_contains($senderLid, '@lid')) {
                $lid = $senderLid;
            }
        }

        $phoneHint = $this->extractPhoneHint($payload, $rawFrom, $chatId);
        $replyTo   = $phoneHint ?? $rawFrom;

        $rawId = $this->stringifyId(
            $payload['id']
                ?? data_get($payload, 'data.id')
                ?? data_get($payload, 'data.key.id')
                ?? ''
        );

        $timestamp = (string) ($payload['t'] ?? $payload['timestamp'] ?? data_get($payload, 'data.t', ''));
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
        $baseUrl = rtrim($session->base_url, '/');
        $token   = $session->auth_token;

        if ($baseUrl === '' || $token === '' || $lid === '') {
            return null;
        }

        $encodedLid = rawurlencode($lid);
        $endpoints  = [
            "{$baseUrl}/contact/pn-lid/{$encodedLid}",
            "{$baseUrl}/contact/{$encodedLid}",
        ];

        foreach ($endpoints as $endpoint) {
            try {
                $response = Http::withToken($token)
                    ->acceptJson()
                    ->timeout(5)
                    ->get($endpoint);

                if (!$response->successful()) {
                    continue;
                }

                $data = $response->json();
                if (!is_array($data)) {
                    continue;
                }

                $candidates = [
                    data_get($data, 'response.phoneNumber._serialized'),
                    data_get($data, 'response.phoneNumber.id'),
                    data_get($data, 'response.phoneNumber'),
                    data_get($data, 'response.pn'),
                    data_get($data, 'phoneNumber._serialized'),
                    data_get($data, 'phoneNumber.id'),
                    data_get($data, 'phoneNumber'),
                    data_get($data, 'pn'),
                    data_get($data, 'response.id._serialized'),
                    data_get($data, 'response.id'),
                ];

                foreach ($candidates as $candidate) {
                    $candidateStr = $this->stringifyId($candidate);
                    if ($candidateStr === '' || str_contains($candidateStr, '@lid')) {
                        continue;
                    }

                    $digits = $this->cleanDigits($candidateStr);
                    if (strlen($digits) >= 8) {
                        return $digits;
                    }
                }
            } catch (Throwable $e) {
                Log::warning('⚠️ [WA-GW][WppConnect] تعذر حل @lid عبر API', [
                    'session'  => $session->name,
                    'lid'      => $lid,
                    'endpoint' => $endpoint,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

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
        $token   = $session->auth_token;

        if ($baseUrl === '' || $token === '' || $recipient === '' || trim($text) === '') {
            Log::error('❌ [WA-GW][WppConnect] إعدادات الجلسة أو بيانات الإرسال ناقصة', [
                'session'   => $session->name,
                'recipient' => $recipient,
            ]);
            return false;
        }

        $isLid  = str_contains($recipient, '@lid');
        $target = $isLid ? $recipient : $this->cleanDigits($recipient);

        if ($target === '') {
            return false;
        }

        if ($simulateTyping) {
            $this->simulateHumanTyping($baseUrl, $token, $target, $text, $isLid);
        }

        $payload = [
            'phone'   => $target,
            'message' => $text,
        ];

        if ($isLid) {
            $payload['isLid'] = true;
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(15)
                ->post("{$baseUrl}/send-message", $payload);

            if ($response->successful()) {
                return true;
            }

            Log::error('❌ [WA-GW][WppConnect] فشل إرسال رسالة الواتساب', [
                'session'   => $session->name,
                'recipient' => $target,
                'status'    => $response->status(),
                'body'      => $response->body(),
            ]);
        } catch (Throwable $e) {
            Log::error('❌ [WA-GW][WppConnect] استثناء أثناء إرسال الرسالة', [
                'session'   => $session->name,
                'recipient' => $target,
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
        $token   = $session->auth_token;

        if ($baseUrl === '' || $token === '') {
            return [
                'connected' => false,
                'status'    => 'misconfigured',
                'raw'       => [],
            ];
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(8)
                ->get("{$baseUrl}/check-connection-session");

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

            $statusField  = $body['status'] ?? null;
            $messageField = strtolower((string) ($body['message'] ?? $body['state'] ?? ''));

            $connected = $statusField === true
                || in_array(strtolower((string) $statusField), ['connected', 'open', 'true'], true)
                || in_array($messageField, ['connected', 'open'], true);

            $statusLabel = $connected
                ? 'connected'
                : ($messageField !== '' ? $messageField : 'disconnected');

            return [
                'connected' => $connected,
                'status'    => $statusLabel,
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

    protected function simulateHumanTyping(
        string $baseUrl,
        string $token,
        string $target,
        string $text,
        bool $isLid
    ): void {
        try {
            $payload = ['phone' => $target];
            if ($isLid) {
                $payload['isLid'] = true;
            }

            Http::withToken($token)
                ->acceptJson()
                ->timeout(3)
                ->post("{$baseUrl}/start-typing", $payload);

            $charCount = mb_strlen($text);
            $delayMicroseconds = $charCount > 300
                ? random_int(3000000, 5000000)
                : random_int(1500000, 3500000);

            usleep($delayMicroseconds);

            Http::withToken($token)
                ->acceptJson()
                ->timeout(3)
                ->post("{$baseUrl}/stop-typing", $payload);
        } catch (Throwable) {
            // تجاوز أخطاء محاكاة الكتابة بهدوء لضمان عدم تعطيل تسليم الرسالة
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function extractPhoneHint(array $payload, string $rawFrom, string $chatId): ?string
    {
        $candidates = [
            data_get($payload, 'sender.pn'),
            data_get($payload, 'data.sender.pn'),
            $payload['fromPn'] ?? null,
            data_get($payload, 'data.fromPn'),
            $payload['participantPn'] ?? null,
            data_get($payload, 'sender.phoneNumber'),
            data_get($payload, 'data.sender.phoneNumber'),
            !str_contains($rawFrom, '@lid') ? $rawFrom : null,
            ($chatId !== '' && !str_contains($chatId, '@lid') && (str_contains($chatId, '@c.us') || str_contains($chatId, '@s.whatsapp.net')))
                ? $chatId
                : null,
        ];

        foreach ($candidates as $candidate) {
            $str = $this->stringifyId($candidate);
            if ($str === '' || str_contains($str, '@lid')) {
                continue;
            }

            $digits = $this->cleanDigits($str);
            if (strlen($digits) >= 8) {
                return $digits;
            }
        }

        return null;
    }

    protected function isIgnoredJid(string $jid): bool
    {
        return str_contains($jid, '@g.us')
            || str_contains($jid, '@newsletter')
            || str_contains($jid, 'broadcast');
    }

    protected function stringifyId(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value['_serialized'] ?? $value['id'] ?? '';
        }

        if (is_string($value) || is_numeric($value)) {
            return trim((string) $value);
        }

        return '';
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
