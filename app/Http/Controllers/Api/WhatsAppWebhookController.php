<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessWhatsAppMessageJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class WhatsAppWebhookController extends Controller
{
    /**
     * استقبال الرسالة الموحدة القادمة من البوابة المركزية للواتساب وإرسالها لطابور المعالجة.
     */
    public function handle(Request $request): JsonResponse
    {
        $senderPhone = (string) $request->attributes->get('sender_phone', '');
        $replyTo     = (string) $request->attributes->get('reply_to', $senderPhone);

        if ($senderPhone === '') {
            return response()->json(['status' => 'ignored_invalid_sender'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $rawMessageText = $request->input('message')
            ?? $request->input('body')
            ?? $request->input('content')
            ?? '';

        $trimmedText = is_scalar($rawMessageText) ? trim((string) $rawMessageText) : '';
        $media       = $this->extractMediaPayload($request->input('media'));

        if ($trimmedText === '' && $media === null) {
            return response()->json(['status' => 'ignored_empty_message'], Response::HTTP_OK);
        }

        $rawMessageId = $request->input('message_id') ?? $request->input('id') ?? '';
        $messageId    = is_scalar($rawMessageId) && trim((string) $rawMessageId) !== ''
            ? trim((string) $rawMessageId)
            : md5($senderPhone . '_' . $trimmedText . '_' . ($media['download_url'] ?? ''));

        // منع معالجة نفس الرسالة مرتين بشكل ذري لمدة دقيقتين
        $cacheKey = 'wa_msg_' . md5($messageId);
        if (!Cache::add($cacheKey, true, 120)) {
            return response()->json(['status' => 'ignored_duplicate'], Response::HTTP_OK);
        }

        try {
            ProcessWhatsAppMessageJob::dispatch($senderPhone, $trimmedText, $messageId, $replyTo, $media);

            return response()->json([
                'status'  => 'success',
                'message' => 'Message queued for processing',
            ], Response::HTTP_OK);
        } catch (Throwable $e) {
            Log::error('❌ [WA-Webhook] خطأ أثناء إرسال الـ Job إلى الـ Queue', [
                'message_id'   => $messageId,
                'sender_phone' => $senderPhone,
                'error'        => $e->getMessage(),
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Failed to dispatch message processing',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * التحقق من بنية بيانات الوسائط الممررة من البوابة المركزية.
     *
     * @return array{download_url: string, category: string, mime_type: string, filename: string, size: int}|null
     */
    protected function extractMediaPayload(mixed $rawMedia): ?array
    {
        if (!is_array($rawMedia)) {
            return null;
        }

        $downloadUrl = trim((string) ($rawMedia['download_url'] ?? ''));
        if ($downloadUrl === '' || !filter_var($downloadUrl, FILTER_VALIDATE_URL)) {
            return null;
        }

        $scheme = strtolower((string) parse_url($downloadUrl, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        // حماية SSRF: يجب أن يطابق رابط تنزيل الوسائط مضيف البوابة المركزية المعتمد في .env
        $gatewayUrl  = trim((string) config('services.whatsapp_client.gateway_url', ''));
        $gatewayHost = $gatewayUrl !== '' ? strtolower((string) parse_url($gatewayUrl, PHP_URL_HOST)) : '';
        $mediaHost   = strtolower((string) parse_url($downloadUrl, PHP_URL_HOST));

        if ($gatewayHost === '' || $mediaHost === '' || !hash_equals($gatewayHost, $mediaHost)) {
            Log::warning('⚠️ [WA-Webhook] تم رفض رابط وسائط من مضيف غير مطابق للبوابة المركزية', [
                'expected_host' => $gatewayHost,
                'provided_host' => $mediaHost,
            ]);
            return null;
        }

        return [
            'download_url' => $downloadUrl,
            'category'     => trim((string) ($rawMedia['category'] ?? 'document')),
            'mime_type'    => trim((string) ($rawMedia['mime_type'] ?? 'application/octet-stream')),
            'filename'     => trim((string) ($rawMedia['filename'] ?? 'media')),
            'size'         => (int) ($rawMedia['size'] ?? 0),
        ];
    }
}
