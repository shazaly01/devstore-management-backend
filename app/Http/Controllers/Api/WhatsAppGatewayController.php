<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\WhatsAppGateway\SendGatewayMessageRequest;
use App\Jobs\ForwardWhatsAppMessageToTenantJob;
use App\Jobs\SendGatewayWhatsAppMessageJob;
use App\Models\WhatsAppGatewayPhone;
use App\Models\WhatsAppGatewaySession;
use App\Models\WhatsAppGatewayTenant;
use App\Services\WhatsAppGateway\GatewayMediaStoreService;
use App\Services\WhatsAppGateway\GatewayRoutingService;
use App\Services\WhatsAppGateway\WhatsAppDriverFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class WhatsAppGatewayController extends Controller
{
    /**
     * استقبال أحداث الواتساب من الجلسة المركزية وتوجيهها لمشروع العميل المناسب.
     */
    public function incoming(
        Request $request,
        string $sessionName,
        WhatsAppDriverFactory $driverFactory,
        GatewayRoutingService $routingService,
        GatewayMediaStoreService $mediaStore
    ): JsonResponse {
        $session = WhatsAppGatewaySession::query()
            ->active()
            ->where('name', $sessionName)
            ->first();

        if ($session === null) {
            return response()->json([
                'status'  => 'session_not_found',
                'message' => 'Active gateway session not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        $providedToken = (string) ($request->query('token') ?? $request->header('X-Webhook-Token') ?? '');
        if ($providedToken === '' || !hash_equals((string) $session->webhook_token, $providedToken)) {
            return response()->json([
                'status'  => 'unauthorized',
                'message' => 'Invalid webhook token.',
            ], Response::HTTP_FORBIDDEN);
        }

        // قراءة الحمولة الخام لتفادي قيام TrimStrings بحذف الرمز المخفي \u{200B} قبل فحص منع الحلقات
        $rawPayload = json_decode((string) $request->getContent(), true);
        $payload    = is_array($rawPayload) ? $rawPayload : $request->all();

        $driver   = $driverFactory->forSession($session);
        $incoming = $driver->parseIncoming($payload);

        if ($incoming === null) {
            return response()->json(['status' => 'ignored_event'], Response::HTTP_OK);
        }

        $dedupKey = "wa_gw_in:{$session->id}:" . md5($incoming->messageId);
        if (!Cache::add($dedupKey, true, 120)) {
            return response()->json(['status' => 'ignored_duplicate'], Response::HTTP_OK);
        }

        $phone = $routingService->resolvePhoneNumber($session, $incoming);
        if ($phone === null) {
            return response()->json(['status' => 'ignored_unresolved_sender'], Response::HTTP_OK);
        }

        $routes = $routingService->getActiveRoutesForPhone($phone, $session->id);
        if (empty($routes)) {
            return response()->json(['status' => 'ignored_unregistered_sender'], Response::HTTP_OK);
        }

        if (!$routingService->checkRateLimit($phone)) {
            return response()->json(['status' => 'ignored_rate_limited'], Response::HTTP_OK);
        }

        $replyTarget = $incoming->replyTo !== '' ? $incoming->replyTo : $phone;

        if ($incoming->media !== null) {
            $category = $mediaStore->resolveAllowedCategory(
                (string) ($incoming->media['mime_type'] ?? ''),
                (string) ($incoming->media['filename'] ?? '')
            );

            if ($category === null) {
                SendGatewayWhatsAppMessageJob::dispatch(
                    $session->id,
                    $replyTarget,
                    '⚠️ نوع الملف المرسل غير مدعوم. الأنواع المدعومة: صوت، صورة، PDF، Word (.docx)، Excel (.xlsx)، CSV.',
                    false
                );

                return response()->json(['status' => 'ignored_unsupported_media'], Response::HTTP_OK);
            }

            $advertisedSize = (int) ($incoming->media['size'] ?? 0);
            if ($advertisedSize > 0 && $advertisedSize > $mediaStore->maxBytesForCategory($category)) {
                SendGatewayWhatsAppMessageJob::dispatch(
                    $session->id,
                    $replyTarget,
                    '⚠️ حجم الملف المرسل أكبر من الحد المسموح به. يرجى إرسال ملف أصغر.',
                    false
                );

                return response()->json(['status' => 'ignored_media_too_large'], Response::HTTP_OK);
            }
        } elseif ($incoming->text !== '') {
            $switchReply = $routingService->handleSwitchCommand($phone, $session->id, $incoming->text, $routes);
            if ($switchReply !== null) {
                SendGatewayWhatsAppMessageJob::dispatch($session->id, $replyTarget, $switchReply, false);

                return response()->json(['status' => 'switch_handled'], Response::HTTP_OK);
            }
        }

        $activeRoute = $routingService->resolveActiveRoute($routes);
        if ($activeRoute === null) {
            return response()->json(['status' => 'ignored_no_active_route'], Response::HTTP_OK);
        }

        ForwardWhatsAppMessageToTenantJob::dispatch(
            (int) $activeRoute['tenant_id'],
            $session->id,
            $session->name,
            $phone,
            $replyTarget,
            $incoming->text,
            $incoming->messageId,
            $incoming->media
        );

        return response()->json(['status' => 'queued'], Response::HTTP_OK);
    }

    /**
     * استقبال طلب إرسال رد من أحد مشاريع العملاء ووضعه في طابور الإرسال المتسلسل.
     */
    public function send(
        SendGatewayMessageRequest $request,
        GatewayRoutingService $routingService
    ): JsonResponse {
        $tenantCode = trim((string) $request->header('X-Tenant-Code', ''));
        $secret     = (string) $request->header('X-Gateway-Secret', '');

        if ($tenantCode === '' || $secret === '') {
            return response()->json([
                'status'  => 'unauthorized',
                'message' => 'Missing gateway authentication headers.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $tenant = WhatsAppGatewayTenant::query()
            ->active()
            ->where('code', $tenantCode)
            ->first();

        if ($tenant === null || !hash_equals((string) $tenant->webhook_secret, $secret)) {
            return response()->json([
                'status'  => 'unauthorized',
                'message' => 'Invalid tenant credentials.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $validated       = $request->validated();
        $normalizedPhone = $routingService->normalizePhone($validated['phone']);

        if ($normalizedPhone === '') {
            return response()->json([
                'status'  => 'invalid_phone',
                'message' => 'Invalid recipient phone number.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $phoneRow = WhatsAppGatewayPhone::query()
            ->with('session:id,is_active')
            ->where('tenant_id', $tenant->id)
            ->where('phone', $normalizedPhone)
            ->where('is_active', true)
            ->whereHas('session', fn ($q) => $q->where('is_active', true))
            ->first();

        if ($phoneRow === null) {
            return response()->json([
                'status'  => 'forbidden_recipient',
                'message' => 'Recipient phone is not authorized for this tenant.',
            ], Response::HTTP_FORBIDDEN);
        }

        $idempotencyKey = trim((string) ($validated['idempotency_key'] ?? ''));
        if ($idempotencyKey !== '') {
            $idemCacheKey = "wa_gw_send_idem:{$tenant->id}:" . md5($idempotencyKey);
            if (!Cache::add($idemCacheKey, true, 300)) {
                return response()->json(['status' => 'ignored_duplicate'], Response::HTTP_OK);
            }
        }

        $targetRecipient = $normalizedPhone;
        $replyTo         = trim((string) ($validated['reply_to'] ?? ''));

        if ($replyTo !== '') {
            $matchesLid   = $phoneRow->lid !== null && $phoneRow->lid !== '' && $replyTo === $phoneRow->lid;
            $matchesPhone = !str_contains($replyTo, '@lid') && $routingService->normalizePhone($replyTo) === $normalizedPhone;

            if ($matchesLid || $matchesPhone) {
                $targetRecipient = $replyTo;
            }
        }

        SendGatewayWhatsAppMessageJob::dispatch(
            $phoneRow->session_id,
            $targetRecipient,
            $validated['message'],
            (bool) ($validated['simulate_typing'] ?? true)
        );

        return response()->json([
            'status'  => 'queued',
            'message' => 'Message queued for delivery.',
        ], Response::HTTP_ACCEPTED);
    }

    /**
     * تنزيل ملف وسائط مؤقت لمرة واحدة فقط خاص بالشركة المصرح لها.
     */
    public function media(
        Request $request,
        string $token,
        GatewayMediaStoreService $mediaStore
    ): Response {
        $tenantCode = trim((string) $request->header('X-Tenant-Code', ''));
        $secret     = (string) $request->header('X-Gateway-Secret', '');

        if ($tenantCode === '' || $secret === '') {
            return response()->json([
                'status'  => 'unauthorized',
                'message' => 'Missing gateway authentication headers.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $tenant = WhatsAppGatewayTenant::query()
            ->active()
            ->where('code', $tenantCode)
            ->first();

        if ($tenant === null || !hash_equals((string) $tenant->webhook_secret, $secret)) {
            return response()->json([
                'status'  => 'unauthorized',
                'message' => 'Invalid tenant credentials.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $media = $mediaStore->consumeForTenant($token, $tenant->id);
        if ($media === null) {
            return response()->json([
                'status'  => 'not_found',
                'message' => 'Media token expired, invalid, or already consumed.',
            ], Response::HTTP_NOT_FOUND);
        }

        return response($media['contents'], Response::HTTP_OK, [
            'Content-Type'     => $media['mime_type'],
            'X-Media-Category' => $media['category'],
            'X-Media-Filename' => rawurlencode($media['filename']),
            'Cache-Control'    => 'no-store, private',
        ]);
    }
}
