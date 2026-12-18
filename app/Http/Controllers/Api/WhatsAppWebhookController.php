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

        if (!is_scalar($rawMessageText)) {
            return response()->json(['status' => 'ignored_empty_message'], Response::HTTP_OK);
        }

        $trimmedText = trim((string) $rawMessageText);
        if ($trimmedText === '') {
            return response()->json(['status' => 'ignored_empty_message'], Response::HTTP_OK);
        }

        $rawMessageId = $request->input('message_id') ?? $request->input('id') ?? '';
        $messageId    = is_scalar($rawMessageId) && trim((string) $rawMessageId) !== ''
            ? trim((string) $rawMessageId)
            : md5($senderPhone . '_' . $trimmedText);

        // منع معالجة نفس الرسالة مرتين بشكل ذري لمدة دقيقتين
        $cacheKey = 'wa_msg_' . md5($messageId);
        if (!Cache::add($cacheKey, true, 120)) {
            return response()->json(['status' => 'ignored_duplicate'], Response::HTTP_OK);
        }

        try {
            ProcessWhatsAppMessageJob::dispatch($senderPhone, $trimmedText, $messageId, $replyTo);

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
}
