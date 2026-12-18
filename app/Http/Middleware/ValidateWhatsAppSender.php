<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ValidateWhatsAppSender
{
    /**
     * التحقق من أن الطلب قادم من البوابة المركزية الموثوقة وأن رقم المرسل موحّد ومصرح له.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // 1. التحقق من المفتاح السري المشترك بين البوابة المركزية ومشروع العميل
        $expectedSecret = (string) config('services.whatsapp_client.gateway_secret', '');
        $providedSecret = (string) $request->header('X-Gateway-Secret', '');

        if ($expectedSecret === '') {
            Log::error('❌ [WA-Middleware] إعداد WHATSAPP_GATEWAY_SECRET غير مضاف في .env');

            return response()->json([
                'status'  => 'misconfigured',
                'message' => 'Gateway secret is not configured.',
            ], Response::HTTP_FORBIDDEN);
        }

        if ($providedSecret === '' || !hash_equals($expectedSecret, $providedSecret)) {
            return response()->json([
                'status'  => 'unauthorized_gateway',
                'message' => 'Invalid gateway secret.',
            ], Response::HTTP_FORBIDDEN);
        }

        // 2. التحقق الإضافي من كود الشركة إن كان معرّفاً في .env
        $expectedTenantCode = trim((string) config('services.whatsapp_client.tenant_code', ''));
        $providedTenantCode = trim((string) $request->header('X-Tenant-Code', ''));

        if ($expectedTenantCode !== '' && ($providedTenantCode === '' || !hash_equals($expectedTenantCode, $providedTenantCode))) {
            return response()->json([
                'status'  => 'unauthorized_tenant',
                'message' => 'Tenant code mismatch.',
            ], Response::HTTP_FORBIDDEN);
        }

        // 3. استخراج وتوحيد رقم المرسل
        $rawSender = $request->input('sender_phone')
            ?? $request->input('from')
            ?? '';

        $senderDigits = $this->normalizePhone(is_scalar($rawSender) ? (string) $rawSender : '');

        if ($senderDigits === '') {
            return response()->json([
                'status'  => 'invalid_sender',
                'message' => 'Missing or invalid sender phone.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // 4. طبقة تحقق إضافية اختيارية: إذا كان WHATSAPP_ADMIN_PHONE محدداً في .env (يدعم عدة أرقام مفصولة بفاصلة)
        $configuredPhones = trim((string) (config('services.wppconnect.admin_phone') ?? ''));
        if ($configuredPhones !== '') {
            $allowedPhones = array_filter(array_map(
                fn (string $item): string => $this->normalizePhone($item),
                explode(',', $configuredPhones)
            ));

            if (!empty($allowedPhones) && !in_array($senderDigits, $allowedPhones, true)) {
                return response()->json([
                    'status'  => 'ignored_unauthorized_sender',
                    'message' => 'Sender phone is not authorized on this tenant.',
                ], Response::HTTP_FORBIDDEN);
            }
        }

        $rawReplyTo = $request->input('reply_to', '');
        $replyTo    = is_scalar($rawReplyTo) ? trim((string) $rawReplyTo) : '';

        $request->attributes->set('sender_phone', $senderDigits);
        $request->attributes->set('reply_to', $replyTo !== '' ? $replyTo : $senderDigits);

        return $next($request);
    }

    /**
     * توحيد صيغة رقم الهاتف إلى أرقام دولية فقط بدون + أو 00 أو نطاقات.
     */
    protected function normalizePhone(string $rawPhone): string
    {
        if (trim($rawPhone) === '') {
            return '';
        }

        $withoutDomain = (string) strtok($rawPhone, '@');
        $withoutDevice = (string) strtok($withoutDomain, ':');
        $digits        = (string) preg_replace('/[^0-9]/', '', $withoutDevice);

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return $digits;
    }
}
