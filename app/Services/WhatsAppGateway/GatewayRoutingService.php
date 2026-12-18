<?php

namespace App\Services\WhatsAppGateway;

use App\Models\WhatsAppGatewayPhone;
use App\Models\WhatsAppGatewaySession;
use App\Services\WhatsAppGateway\DTOs\IncomingWhatsAppMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class GatewayRoutingService
{
    public const UNRESOLVED_LID_SENTINEL = '__UNRESOLVED__';

    public function __construct(
        protected WhatsAppDriverFactory $driverFactory
    ) {}

    /**
     * توحيد صيغة رقم الهاتف إلى أرقام دولية فقط بدون + أو 00 أو نطاقات.
     */
    public function normalizePhone(string $raw): string
    {
        if (trim($raw) === '') {
            return '';
        }

        $withoutDomain = (string) strtok($raw, '@');
        $withoutDevice = (string) strtok($withoutDomain, ':');
        $digits        = (string) preg_replace('/[^0-9]/', '', $withoutDevice);

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return $digits;
    }

    /**
     * استخراج رقم الهاتف الحقيقي للرسالة مع معالجة معرفات الخصوصية (@lid) وتخزينها مؤقتاً وفي القاعدة.
     */
    public function resolvePhoneNumber(WhatsAppGatewaySession $session, IncomingWhatsAppMessage $message): ?string
    {
        if ($message->phoneHint !== null && $message->phoneHint !== '') {
            $phone = $this->normalizePhone($message->phoneHint);
            if (strlen($phone) >= 8) {
                if ($message->lid !== null && $message->lid !== '') {
                    $this->bindLidToPhone($phone, $message->lid);
                }

                return $phone;
            }
        }

        if ($message->lid === null || $message->lid === '') {
            return null;
        }

        $cacheKey = $this->lidCacheKey($message->lid);
        $cached   = Cache::get($cacheKey);

        if (is_string($cached)) {
            return $cached === self::UNRESOLVED_LID_SENTINEL ? null : $cached;
        }

        $dbPhone = WhatsAppGatewayPhone::query()
            ->where('lid', $message->lid)
            ->where('is_active', true)
            ->value('phone');

        if (is_string($dbPhone) && $dbPhone !== '') {
            $normalized = $this->normalizePhone($dbPhone);
            Cache::put($cacheKey, $normalized, now()->addDay());

            return $normalized;
        }

        $driver   = $this->driverFactory->forSession($session);
        $resolved = $driver->resolvePhoneFromLid($session, $message->lid);

        if ($resolved !== null) {
            $normalized = $this->normalizePhone($resolved);
            if (strlen($normalized) >= 8) {
                $this->bindLidToPhone($normalized, $message->lid);

                return $normalized;
            }
        }

        // تخزين مؤقت سلبي لمدة 5 دقائق لمنع إغراق خادم الواتساب بطلبات من أرقام غير معروفة
        Cache::put($cacheKey, self::UNRESOLVED_LID_SENTINEL, now()->addMinutes(5));

        return null;
    }

    /**
     * جلب جميع الشركات النشطة المرتبطة بهذا الرقم ضمن جلسة معينة.
     *
     * @return array<int, array{
     *     phone_id: int,
     *     tenant_id: int,
     *     tenant_code: string,
     *     tenant_name: string,
     *     webhook_url: string,
     *     is_active_context: bool,
     *     label: ?string
     * }>
     */
    public function getActiveRoutesForPhone(string $phone, int $sessionId): array
    {
        $normalized = $this->normalizePhone($phone);
        if ($normalized === '') {
            return [];
        }

        $cacheKey = $this->routeCacheKey($normalized, $sessionId);

        /** @var array<int, array<string, mixed>> $routes */
        $routes = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($normalized, $sessionId): array {
            return WhatsAppGatewayPhone::query()
                ->with(['tenant:id,name,code,webhook_url,is_active', 'session:id,is_active'])
                ->where('phone', $normalized)
                ->where('session_id', $sessionId)
                ->where('is_active', true)
                ->whereHas('tenant', fn ($q) => $q->where('is_active', true))
                ->whereHas('session', fn ($q) => $q->where('is_active', true))
                ->orderBy('id')
                ->get()
                ->map(fn (WhatsAppGatewayPhone $row): array => [
                    'phone_id'          => $row->id,
                    'tenant_id'         => $row->tenant_id,
                    'tenant_code'       => $row->tenant->code,
                    'tenant_name'       => $row->tenant->name,
                    'webhook_url'       => $row->tenant->webhook_url,
                    'is_active_context' => (bool) $row->is_active_context,
                    'label'             => $row->label,
                ])
                ->values()
                ->all();
        });

        return $routes;
    }

    /**
     * اختيار الشركة النشطة حالياً لهذا الرقم (مع fallback آمن لأول شركة نشطة).
     *
     * @param  array<int, array<string, mixed>>  $routes
     * @return array<string, mixed>|null
     */
    public function resolveActiveRoute(array $routes): ?array
    {
        if (empty($routes)) {
            return null;
        }

        foreach ($routes as $route) {
            if (!empty($route['is_active_context'])) {
                return $route;
            }
        }

        return $routes[0];
    }

    /**
     * معالجة أوامر عرض وتبديل الشركات للملاك المرتبطين بأكثر من شركة بنفس الرقم.
     * يعيد نص الرد إن كانت الرسالة أمر تبديل، أو null لمتابعة التوجيه للشركة النشطة.
     *
     * @param  array<int, array<string, mixed>>  $routes
     */
    public function handleSwitchCommand(string $phone, int $sessionId, string $text, array $routes): ?string
    {
        if (empty($routes)) {
            return null;
        }

        $trimmed = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        if (preg_match('/^(شركاتي|تبديل|تبديل الشركة|تغيير الشركة|companies|switch)$/iu', $trimmed)) {
            return $this->formatTenantListReply($routes);
        }

        if (!preg_match('/^(?:تبديل|تغيير|switch)\s+(.+)$/iu', $trimmed, $matches)) {
            return null;
        }

        if (count($routes) === 1) {
            return "ℹ️ رقمك مرتبط بشركة واحدة فقط:\n• {$routes[0]['tenant_name']}";
        }

        $selector = trim($matches[1]);
        $chosen   = $this->matchTenantSelector($routes, $selector);

        if ($chosen === null) {
            return "⚠️ لم يتم العثور على الشركة المطلوبة.\n\n" . $this->formatTenantListReply($routes);
        }

        $normalized = $this->normalizePhone($phone);

        DB::transaction(function () use ($normalized, $sessionId, $chosen): void {
            WhatsAppGatewayPhone::query()
                ->where('phone', $normalized)
                ->where('session_id', $sessionId)
                ->update(['is_active_context' => false]);

            WhatsAppGatewayPhone::query()
                ->where('id', $chosen['phone_id'])
                ->update(['is_active_context' => true]);
        });

        $this->forgetRouteCache($normalized, $sessionId);

        return "✅ تم التبديل إلى: *{$chosen['tenant_name']}*\nيمكنك الآن إرسال استعلاماتك.";
    }

    /**
     * التحقق من معدل الطلبات لكل رقم مسجل لحماية الرقم المركزي ورصيد الذكاء الاصطناعي.
     */
    public function checkRateLimit(string $phone): bool
    {
        $maxAttempts = max(1, (int) config('services.whatsapp_gateway.rate_limit_per_minute', 6));
        $key         = 'wa_gw_rl:' . $this->normalizePhone($phone);

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            return false;
        }

        RateLimiter::hit($key, 60);

        return true;
    }

    public function bindLidToPhone(string $phone, string $lid): void
    {
        $normalized = $this->normalizePhone($phone);
        if ($normalized === '' || $lid === '') {
            return;
        }

        WhatsAppGatewayPhone::query()
            ->where('phone', $normalized)
            ->where(function ($query) use ($lid): void {
                $query->whereNull('lid')->orWhere('lid', '!=', $lid);
            })
            ->update(['lid' => $lid]);

        Cache::put($this->lidCacheKey($lid), $normalized, now()->addDay());
    }

    public function forgetRouteCache(string $phone, int $sessionId): void
    {
        Cache::forget($this->routeCacheKey($this->normalizePhone($phone), $sessionId));
    }

    public function forgetLidCache(string $lid): void
    {
        Cache::forget($this->lidCacheKey($lid));
    }

    /**
     * @param  array<int, array<string, mixed>>  $routes
     */
    protected function formatTenantListReply(array $routes): string
    {
        if (count($routes) === 1) {
            return "🏢 رقمك مرتبط حالياً بشركة واحدة:\n• {$routes[0]['tenant_name']}";
        }

        $active = $this->resolveActiveRoute($routes);
        $lines  = ["🏢 *الشركات المرتبطة برقمك:*"];

        foreach ($routes as $index => $route) {
            $num    = $index + 1;
            $marker = ($active !== null && $route['phone_id'] === $active['phone_id']) ? ' ✅' : '';
            $lines[] = "{$num}. {$route['tenant_name']} ({$route['tenant_code']}){$marker}";
        }

        $lines[] = '';
        $lines[] = 'للتبديل أرسل مثلاً: *تبديل 2*';

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, array<string, mixed>>  $routes
     * @return array<string, mixed>|null
     */
    protected function matchTenantSelector(array $routes, string $selector): ?array
    {
        if (ctype_digit($selector)) {
            $index = (int) $selector - 1;
            return $routes[$index] ?? null;
        }

        $needle = mb_strtolower($selector);

        foreach ($routes as $route) {
            if (mb_strtolower((string) $route['tenant_code']) === $needle) {
                return $route;
            }
        }

        foreach ($routes as $route) {
            if (mb_strtolower((string) $route['tenant_name']) === $needle) {
                return $route;
            }
        }

        foreach ($routes as $route) {
            if (str_contains(mb_strtolower((string) $route['tenant_name']), $needle)) {
                return $route;
            }
        }

        return null;
    }

    protected function routeCacheKey(string $phone, int $sessionId): string
    {
        return "wa_gw_routes:{$sessionId}:{$phone}";
    }

    protected function lidCacheKey(string $lid): string
    {
        return 'wa_gw_lid:' . md5($lid);
    }
}
