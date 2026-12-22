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

        $messageType = strtolower((string) ($payload['type'] ?? data_get($payload, 'data.type', '')));
        $isMediaType = in_array($messageType, ['ptt', 'audio', 'image', 'document'], true);

        // قبول النصوص أو الوسائط المدعومة فقط (تجاهل الفيديو/الملصقات/المواقع)
        if ($messageType !== '' && !$isMediaType && !in_array($messageType, ['chat', 'extended_text'], true)) {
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

        $rawBody = $isMediaType
            ? ($payload['caption'] ?? data_get($payload, 'data.caption') ?? '')
            : (
                $payload['body']
                ?? $payload['content']
                ?? data_get($payload, 'data.body')
                ?? data_get($payload, 'data.content')
                ?? ''
            );

        if (is_array($rawBody)) {
            $rawBody = '';
        }

        $text = trim((string) $rawBody);
        if (!$isMediaType && ($text === '' || str_starts_with($text, "\u{200B}"))) {
            return null;
        }
        if ($text !== '' && str_starts_with($text, "\u{200B}")) {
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
        $messageId = $rawId !== '' ? $rawId : md5($rawFrom . '_' . $text . '_' . $messageType . '_' . $timestamp);

        $media = null;
        if ($isMediaType) {
            $rawMime  = trim((string) ($payload['mimetype'] ?? data_get($payload, 'data.mimetype') ?? ''));
            $filename = trim((string) ($payload['filename'] ?? data_get($payload, 'data.filename') ?? ''));
            $size     = (int) ($payload['size'] ?? data_get($payload, 'data.size') ?? 0);
            $category = match ($messageType) {
                'ptt', 'audio' => 'audio',
                'image'        => 'image',
                default        => (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'pdf' || str_contains(strtolower($rawMime), 'pdf'))
                    ? 'pdf'
                    : 'document',
            };

            if ($rawMime === '') {
                $rawMime = match ($category) {
                    'audio' => 'audio/ogg',
                    'image' => 'image/jpeg',
                    default => '',
                };
            }

            if ($filename === '') {
                $filename = match ($category) {
                    'audio' => 'voice.ogg',
                    'image' => 'image.jpg',
                    default => '',
                };
            }

            $media = [
                'category'  => $category,
                'mime_type' => $rawMime,
                'filename'  => $filename,
                'size'      => $size,
                'source'    => [
                    'message_id' => $messageId,
                    'type'       => $messageType,
                ],
            ];
        }

        return new IncomingWhatsAppMessage(
            messageId: $messageId,
            rawFrom: $rawFrom,
            replyTo: $replyTo,
            phoneHint: $phoneHint,
            lid: $lid,
            text: $text,
            isGroup: false,
            fromMe: false,
            media: $media,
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
    public function downloadMedia(WhatsAppGatewaySession $session, IncomingWhatsAppMessage $message): ?array
    {
        $baseUrl = rtrim($session->base_url, '/');
        $token   = $session->auth_token;
        $media   = $message->media;

        if ($baseUrl === '' || $token === '' || !is_array($media)) {
            return null;
        }

        $msgId = (string) ($media['source']['message_id'] ?? $message->messageId);
        if ($msgId === '') {
            return null;
        }

        $encodedId = rawurlencode($msgId);

        try {
            $response = Http::withToken($token)
                ->timeout(20)
                ->get("{$baseUrl}/get-media-by-message/{$encodedId}");

            if (!$response->successful()) {
                Log::warning('⚠️ [WA-GW][WppConnect] فشل تحميل الوسائط من الجلسة', [
                    'session'    => $session->name,
                    'message_id' => $msgId,
                    'status'     => $response->status(),
                ]);
                return null;
            }

            $contentType = strtolower((string) $response->header('Content-Type', ''));
            $mime        = (string) ($media['mime_type'] ?? '');
            $filename    = (string) ($media['filename'] ?? '');
            $bytes       = '';

            if (str_contains($contentType, 'application/json')) {
                $json = $response->json();
                if (!is_array($json)) {
                    return null;
                }

                $rawBase64 = (string) (
                    $json['base64']
                    ?? data_get($json, 'response.base64')
                    ?? data_get($json, 'data.base64')
                    ?? $json['body']
                    ?? ''
                );

                if (str_starts_with($rawBase64, 'data:')) {
                    if (preg_match('/^data:([^;]+)(?:;[^,]+)*;base64,(.+)$/s', $rawBase64, $m)) {
                        $mime      = $mime !== '' ? $mime : $m[1];
                        $rawBase64 = $m[2];
                    }
                }

                $mime     = $mime !== '' ? $mime : (string) ($json['mimetype'] ?? data_get($json, 'response.mimetype') ?? '');
                $filename = $filename !== '' ? $filename : (string) ($json['filename'] ?? data_get($json, 'response.filename') ?? '');
                $decoded  = base64_decode($rawBase64, true);
                $bytes    = $decoded === false ? '' : $decoded;
            } else {
                $bytes = $response->body();
                if ($mime === '' && $contentType !== '' && $contentType !== 'application/octet-stream') {
                    $mime = $contentType;
                }
            }

            if ($bytes === '') {
                return null;
            }

            return [
                'contents'  => $bytes,
                'mime_type' => $mime,
                'filename'  => $filename,
            ];
        } catch (Throwable $e) {
            Log::warning('⚠️ [WA-GW][WppConnect] استثناء أثناء تحميل الوسائط', [
                'session'    => $session->name,
                'message_id' => $msgId,
                'error'      => $e->getMessage(),
            ]);
            return null;
        }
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

    /**
     * {@inheritdoc}
     */
    public function startTyping(WhatsAppGatewaySession $session, string $recipient): void
    {
        $baseUrl = rtrim($session->base_url, '/');
        $token   = $session->auth_token;
        $isLid   = str_contains($recipient, '@lid');
        $target  = $isLid ? $recipient : $this->cleanDigits($recipient);

        if ($baseUrl === '' || $token === '' || $target === '') {
            return;
        }

        try {
            $payload = ['phone' => $target];
            if ($isLid) {
                $payload['isLid'] = true;
            }

            Http::withToken($token)
                ->acceptJson()
                ->timeout(3)
                ->post("{$baseUrl}/start-typing", $payload);
        } catch (Throwable) {
            // مؤشر الكتابة تحسين بصري فقط ولا يجب أن يعطل استلام الرسالة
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

            // مؤشر "يكتب..." يبدأ أصلاً فور استلام الرسالة، فيكفي تأخير قصير قبل الإرسال
            $charCount = mb_strlen($text);
            $delayMicroseconds = $charCount > 300
                ? random_int(800000, 1500000)
                : random_int(400000, 1000000);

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
