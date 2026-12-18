<?php

namespace App\Console\Commands;

use App\Models\WhatsAppGatewayPhone;
use App\Models\WhatsAppGatewaySession;
use App\Models\WhatsAppGatewayTenant;
use App\Services\WhatsAppGateway\GatewayRoutingService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class WhatsAppGatewayManageCommand extends Command
{
    protected $signature = 'wa-gateway:manage
        {action? : setup-session | add-tenant | bind-phone | unbind-phone | status}';

    protected $description = 'إدارة جلسات وعملاء وأرقام البوابة المركزية للواتساب';

    public function handle(GatewayRoutingService $routingService): int
    {
        $action = $this->argument('action');

        if ($action === null) {
            $choice = $this->choice('اختر العملية المطلوبة', [
                'setup-session' => 'إعداد أو تحديث جلسة واتساب (WPPConnect / Baileys)',
                'add-tenant'    => 'إضافة أو تحديث شركة (عميل ERP) وطباعة إعدادات .env',
                'bind-phone'    => 'ربط رقم هاتف بشركة وجلسة',
                'unbind-phone'  => 'إيقاف ربط رقم هاتف بشركة',
                'status'        => 'عرض حالة الجلسات والشركات والأرقام',
            ], 'status');

            $action = $choice;
        }

        return match ($action) {
            'setup-session' => $this->setupSession(),
            'add-tenant'    => $this->addTenant(),
            'bind-phone'    => $this->bindPhone($routingService),
            'unbind-phone'  => $this->unbindPhone($routingService),
            'status'        => $this->showStatus(),
            default         => $this->invalidAction($action),
        };
    }

    protected function setupSession(): int
    {
        $name = trim((string) $this->ask('اسم الجلسة بالإنجليزية (مثال: main_bot)', 'main_bot'));
        if ($name === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $name)) {
            $this->error('اسم الجلسة غير صالح. استخدم حروفاً إنجليزية وأرقاماً وشرطة فقط.');
            return self::FAILURE;
        }

        $driver = $this->choice(
            'نوع المحرك (Driver)',
            [WhatsAppGatewaySession::DRIVER_WPPCONNECT, WhatsAppGatewaySession::DRIVER_BAILEYS],
            0
        );

        $defaultUrl = $driver === WhatsAppGatewaySession::DRIVER_WPPCONNECT
            ? "http://127.0.0.1:21465/api/{$name}"
            : 'http://127.0.0.1:8080';

        $baseUrl = rtrim(trim((string) $this->ask('رابط خادم الواتساب (base_url)', $defaultUrl)), '/');
        if (!str_starts_with($baseUrl, 'http://') && !str_starts_with($baseUrl, 'https://')) {
            $this->error('الرابط يجب أن يبدأ بـ http:// أو https://');
            return self::FAILURE;
        }

        $authToken = trim((string) $this->secret('توكن/مفتاح المصادقة للجلسة (Bearer Token أو Evolution API Key)'));
        $existing  = WhatsAppGatewaySession::withTrashed()->where('name', $name)->first();

        if ($authToken === '' && $existing === null) {
            $this->error('التوكن مطلوب عند إنشاء جلسة جديدة.');
            return self::FAILURE;
        }

        $rotateWebhookToken = $existing === null || $this->confirm('هل تريد توليد رمز Webhook جديد؟', false);
        $webhookToken       = $rotateWebhookToken ? Str::random(48) : $existing->webhook_token;

        $session = $existing ?? new WhatsAppGatewaySession(['name' => $name]);
        $session->driver        = $driver;
        $session->base_url      = $baseUrl;
        $session->webhook_token = $webhookToken;
        $session->is_active     = true;

        if ($authToken !== '') {
            $session->auth_token = $authToken;
        }

        if ($session->trashed()) {
            $session->restore();
        } else {
            $session->save();
        }

        $webhookUrl = rtrim((string) config('app.url'), '/') . "/api/whatsapp-gateway/incoming/{$session->name}?token={$webhookToken}";

        $this->newLine();
        $this->info("✅ تم حفظ الجلسة [{$session->name}] بنجاح ({$session->driver}).");
        $this->line('رابط الـ Webhook الذي تضعه في إعدادات خادم الواتساب:');
        $this->line($webhookUrl);
        $this->newLine();

        return self::SUCCESS;
    }

    protected function addTenant(): int
    {
        $code = strtolower(trim((string) $this->ask('كود الشركة بالإنجليزية (مثال: client1)')));
        if ($code === '' || !preg_match('/^[a-z0-9_-]+$/', $code)) {
            $this->error('كود الشركة غير صالح. استخدم حروفاً إنجليزية صغيرة وأرقاماً وشرطة فقط.');
            return self::FAILURE;
        }

        $existing = WhatsAppGatewayTenant::withTrashed()->where('code', $code)->first();

        $name = trim((string) $this->ask('اسم الشركة للعرض', $existing?->name ?? ''));
        if ($name === '') {
            $this->error('اسم الشركة مطلوب.');
            return self::FAILURE;
        }

        $webhookUrl = trim((string) $this->ask(
            'رابط Webhook لمشروع العميل',
            $existing?->webhook_url ?? 'https://client-domain.com/api/whatsapp/webhook'
        ));

        if (!str_starts_with($webhookUrl, 'http://') && !str_starts_with($webhookUrl, 'https://')) {
            $this->error('رابط الـ Webhook يجب أن يبدأ بـ http:// أو https://');
            return self::FAILURE;
        }

        $rotateSecret = $existing === null || $this->confirm('هل تريد توليد مفتاح أمان (WHATSAPP_GATEWAY_SECRET) جديد؟', false);
        $secret       = $rotateSecret ? Str::random(48) : $existing->webhook_secret;

        $tenant = $existing ?? new WhatsAppGatewayTenant(['code' => $code]);
        $tenant->name           = $name;
        $tenant->webhook_url    = $webhookUrl;
        $tenant->webhook_secret = $secret;
        $tenant->is_active      = true;

        if ($tenant->trashed()) {
            $tenant->restore();
        } else {
            $tenant->save();
        }

        $gatewaySendUrl = rtrim((string) config('app.url'), '/') . '/api/whatsapp-gateway/send';

        $this->newLine();
        $this->info("✅ تم حفظ الشركة [{$tenant->name}] ({$tenant->code}) بنجاح.");
        $this->line('انسخ هذه الأسطر إلى ملف .env في مشروع العميل:');
        $this->newLine();
        $this->line('WHATSAPP_GATEWAY_ENABLED=false');
        $this->line("WHATSAPP_GATEWAY_URL={$gatewaySendUrl}");
        $this->line("WHATSAPP_TENANT_CODE={$tenant->code}");
        $this->line("WHATSAPP_GATEWAY_SECRET={$secret}");
        $this->newLine();

        return self::SUCCESS;
    }

    protected function bindPhone(GatewayRoutingService $routingService): int
    {
        $tenants = WhatsAppGatewayTenant::query()->active()->orderBy('code')->get();
        if ($tenants->isEmpty()) {
            $this->error('لا توجد شركات مفعّلة. نفّذ أولاً: php artisan wa-gateway:manage add-tenant');
            return self::FAILURE;
        }

        $sessions = WhatsAppGatewaySession::query()->active()->orderBy('name')->get();
        if ($sessions->isEmpty()) {
            $this->error('لا توجد جلسات واتساب مفعّلة. نفّذ أولاً: php artisan wa-gateway:manage setup-session');
            return self::FAILURE;
        }

        $tenantCode = $this->choice(
            'اختر الشركة',
            $tenants->mapWithKeys(fn (WhatsAppGatewayTenant $t) => [$t->code => "{$t->name} ({$t->code})"])->all()
        );
        $tenant = $tenants->firstWhere('code', $tenantCode);

        $sessionName = $this->choice(
            'اختر الجلسة',
            $sessions->mapWithKeys(fn (WhatsAppGatewaySession $s) => [$s->name => "{$s->name} ({$s->driver})"])->all()
        );
        $session = $sessions->firstWhere('name', $sessionName);

        $rawPhone = (string) $this->ask('رقم الهاتف بالصيغة الدولية (مثال: 249922621110)');
        $phone    = $routingService->normalizePhone($rawPhone);

        if (strlen($phone) < 8) {
            $this->error('رقم الهاتف غير صالح. أدخل الرقم كاملاً برمز الدولة.');
            return self::FAILURE;
        }

        $label = trim((string) $this->ask('وصف اختياري للرقم (مثال: المدير العام)', ''));

        $existing = WhatsAppGatewayPhone::withTrashed()
            ->where('tenant_id', $tenant->id)
            ->where('phone', $phone)
            ->first();

        $hasOtherActiveContext = WhatsAppGatewayPhone::query()
            ->where('phone', $phone)
            ->where('session_id', $session->id)
            ->where('is_active', true)
            ->where('is_active_context', true)
            ->when($existing !== null, fn ($q) => $q->where('id', '!=', $existing->id))
            ->exists();

        $record = $existing ?? new WhatsAppGatewayPhone([
            'tenant_id' => $tenant->id,
            'phone'     => $phone,
        ]);

        $record->session_id        = $session->id;
        $record->label             = $label !== '' ? $label : $record->label;
        $record->is_active         = true;
        $record->is_active_context = !$hasOtherActiveContext;

        if ($record->trashed()) {
            $record->restore();
        } else {
            $record->save();
        }

        $routingService->forgetRouteCache($phone, $session->id);

        $this->info("✅ تم ربط الرقم [{$phone}] بشركة [{$tenant->name}] عبر الجلسة [{$session->name}].");

        return self::SUCCESS;
    }

    protected function unbindPhone(GatewayRoutingService $routingService): int
    {
        $rawPhone = (string) $this->ask('رقم الهاتف المراد فك ربطه');
        $phone    = $routingService->normalizePhone($rawPhone);

        $records = WhatsAppGatewayPhone::query()
            ->with(['tenant:id,name,code', 'session:id,name'])
            ->where('phone', $phone)
            ->get();

        if ($records->isEmpty()) {
            $this->warn("لا توجد ارتباطات نشطة للرقم [{$phone}].");
            return self::SUCCESS;
        }

        $options = $records->mapWithKeys(fn (WhatsAppGatewayPhone $r) => [
            (string) $r->id => "{$r->tenant->name} ({$r->tenant->code}) - {$r->session->name}",
        ])->all();

        $selectedId = (int) $this->choice('اختر الارتباط المراد إيقافه', $options);
        $record     = $records->firstWhere('id', $selectedId);

        if ($record === null) {
            return self::FAILURE;
        }

        $record->is_active         = false;
        $record->is_active_context = false;
        $record->save();

        $routingService->forgetRouteCache($phone, $record->session_id);

        $this->info("✅ تم إيقاف ارتباط الرقم [{$phone}] بشركة [{$record->tenant->name}].");

        return self::SUCCESS;
    }

    protected function showStatus(): int
    {
        $this->info('--- جلسات الواتساب ---');
        $sessions = WhatsAppGatewaySession::query()->orderBy('id')->get();
        $this->table(
            ['ID', 'Name', 'Driver', 'Active', 'Last Status', 'Last Checked'],
            $sessions->map(fn (WhatsAppGatewaySession $s) => [
                $s->id,
                $s->name,
                $s->driver,
                $s->is_active ? 'Yes' : 'No',
                $s->last_status ?? '-',
                $s->last_checked_at?->toDateTimeString() ?? '-',
            ])->all()
        );

        $this->info('--- الشركات المرتبطة ---');
        $tenants = WhatsAppGatewayTenant::query()->withCount('phones')->orderBy('id')->get();
        $this->table(
            ['ID', 'Code', 'Name', 'Webhook URL', 'Phones', 'Active'],
            $tenants->map(fn (WhatsAppGatewayTenant $t) => [
                $t->id,
                $t->code,
                $t->name,
                $t->webhook_url,
                $t->phones_count,
                $t->is_active ? 'Yes' : 'No',
            ])->all()
        );

        $this->info('--- الأرقام المسجلة ---');
        $phones = WhatsAppGatewayPhone::query()->with(['tenant:id,code', 'session:id,name'])->orderBy('phone')->get();
        $this->table(
            ['ID', 'Phone', 'Tenant', 'Session', 'Label', 'Context', 'Active', 'LID'],
            $phones->map(fn (WhatsAppGatewayPhone $p) => [
                $p->id,
                $p->phone,
                $p->tenant?->code ?? '-',
                $p->session?->name ?? '-',
                $p->label ?? '-',
                $p->is_active_context ? 'Active' : '-',
                $p->is_active ? 'Yes' : 'No',
                $p->lid ? 'Yes' : '-',
            ])->all()
        );

        return self::SUCCESS;
    }

    protected function invalidAction(string $action): int
    {
        $this->error("إجراء غير معروف: {$action}");
        $this->line('الإجراءات المتاحة: setup-session, add-tenant, bind-phone, unbind-phone, status');

        return self::FAILURE;
    }
}
