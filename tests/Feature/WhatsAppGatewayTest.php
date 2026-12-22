<?php

namespace Tests\Feature;

use App\Jobs\ForwardWhatsAppMessageToTenantJob;
use App\Jobs\ProcessWhatsAppMessageJob;
use App\Jobs\SendGatewayWhatsAppMessageJob;
use App\Models\WhatsAppGatewayPhone;
use App\Models\WhatsAppGatewaySession;
use App\Models\WhatsAppGatewayTenant;
use App\Services\LicenseService;
use App\Services\WhatsApp\WhatsAppResponseService;
use App\Services\WhatsAppGateway\Drivers\BaileysEvolutionDriver;
use App\Services\WhatsAppGateway\WhatsAppDriverFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WhatsAppGatewayTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config()->set('services.whatsapp_gateway.enabled', true);
        config()->set('services.whatsapp_gateway.rate_limit_per_minute', 6);
        config()->set('services.whatsapp_gateway.alert_telegram_bot_token', '');
        config()->set('services.whatsapp_gateway.alert_telegram_chat_id', '');
        config()->set('services.whatsapp_gateway.alert_email', '');

        $licenseMock = $this->mock(LicenseService::class);
        $licenseMock->shouldReceive('getStatus')->andReturn([
            'is_read_only' => false,
            'message'      => 'Active',
        ]);
    }

    protected function makeSession(array $overrides = []): WhatsAppGatewaySession
    {
        return WhatsAppGatewaySession::query()->create(array_merge([
            'name'          => 'main_bot',
            'driver'        => WhatsAppGatewaySession::DRIVER_WPPCONNECT,
            'base_url'      => 'http://127.0.0.1:21465/api/main_bot',
            'auth_token'    => 'wpp-secret-token',
            'webhook_token' => 'hook-token-12345',
            'is_active'     => true,
        ], $overrides));
    }

    protected function makeTenant(array $overrides = []): WhatsAppGatewayTenant
    {
        return WhatsAppGatewayTenant::query()->create(array_merge([
            'name'           => 'الشركة الأولى',
            'code'           => 'client1',
            'webhook_url'    => 'https://client1.example.com/api/whatsapp/webhook',
            'webhook_secret' => 'tenant-secret-1',
            'is_active'      => true,
        ], $overrides));
    }

    protected function makePhone(
        WhatsAppGatewayTenant $tenant,
        WhatsAppGatewaySession $session,
        array $overrides = []
    ): WhatsAppGatewayPhone {
        return WhatsAppGatewayPhone::query()->create(array_merge([
            'tenant_id'         => $tenant->id,
            'session_id'        => $session->id,
            'phone'             => '249922621110',
            'lid'               => null,
            'label'             => 'المدير العام',
            'is_active'         => true,
            'is_active_context' => true,
        ], $overrides));
    }

    public function test_gateway_routes_return_404_when_disabled(): void
    {
        config()->set('services.whatsapp_gateway.enabled', false);

        $this->postJson('/api/whatsapp-gateway/incoming/main_bot?token=abc', [])
            ->assertNotFound();

        $this->postJson('/api/whatsapp-gateway/send', [])
            ->assertNotFound();
    }

    public function test_gateway_and_webhook_routes_bypass_read_only_license(): void
    {
        $licenseMock = $this->mock(LicenseService::class);
        $licenseMock->shouldReceive('getStatus')->andReturn([
            'is_read_only' => true,
            'message'      => 'License expired',
        ]);

        // إذا مرّت على CheckLicenseStatus فستعيد 402، والمطلوب أن تعيد 404/401/403 من المتحكم نفسه
        $this->postJson('/api/whatsapp-gateway/incoming/missing?token=x', [])
            ->assertNotFound();

        $this->postJson('/api/whatsapp-gateway/send', [
            'phone'   => '249922621110',
            'message' => 'test',
        ])->assertUnauthorized();

        config()->set('services.whatsapp_client.gateway_secret', 'expected-secret');
        $this->postJson('/api/whatsapp/webhook', [])
            ->assertForbidden();
    }

    public function test_incoming_rejects_invalid_session_or_token(): void
    {
        $session = $this->makeSession();

        $this->postJson('/api/whatsapp-gateway/incoming/unknown?token=' . $session->webhook_token, [])
            ->assertNotFound();

        $this->postJson('/api/whatsapp-gateway/incoming/main_bot?token=wrong', [])
            ->assertForbidden();
    }

    public function test_incoming_filters_non_message_groups_media_and_from_me_events(): void
    {
        Queue::fake();
        $session = $this->makeSession();
        $tenant  = $this->makeTenant();
        $this->makePhone($tenant, $session);

        $url = '/api/whatsapp-gateway/incoming/main_bot?token=' . $session->webhook_token;

        $ignoredPayloads = [
            ['event' => 'onack', 'from' => '249922621110@c.us', 'body' => 'hello'],
            ['event' => 'onpresencechanged', 'from' => '249922621110@c.us', 'body' => 'hello'],
            ['event' => 'onselfmessage', 'from' => '249922621110@c.us', 'body' => 'hello'],
            ['event' => 'onanymessage', 'from' => '249922621110@c.us', 'body' => 'hello'],
            ['event' => 'onmessage', 'from' => '249922621110@c.us', 'fromMe' => true, 'body' => 'hello'],
            ['event' => 'onmessage', 'from' => '123456@g.us', 'isGroupMsg' => true, 'body' => 'hello'],
            ['event' => 'onmessage', 'from' => 'status@broadcast', 'body' => 'status'],
            ['event' => 'onmessage', 'from' => '12345@newsletter', 'body' => 'news'],
            ['event' => 'onmessage', 'type' => 'sticker', 'from' => '249922621110@c.us', 'body' => '/9j/4AAQSkZJRg=='],
            ['event' => 'onmessage', 'type' => 'chat', 'from' => '249922621110@c.us', 'body' => '   '],
            ['event' => 'onmessage', 'type' => 'chat', 'from' => '249922621110@c.us', 'body' => "\u{200B}bot reply"],
        ];

        foreach ($ignoredPayloads as $payload) {
            $this->postJson($url, $payload)
                ->assertOk()
                ->assertJson(['status' => 'ignored_event']);
        }

        Queue::assertNothingPushed();
    }

    public function test_incoming_queues_valid_message_and_deduplicates_and_ignores_strangers(): void
    {
        Queue::fake();
        $session = $this->makeSession();
        $tenant  = $this->makeTenant();
        $this->makePhone($tenant, $session);

        $url = '/api/whatsapp-gateway/incoming/main_bot?token=' . $session->webhook_token;

        // 1. رسالة مسجلة صحيحة
        $this->postJson($url, [
            'event' => 'onmessage',
            'type'  => 'chat',
            'id'    => 'msg_001',
            'from'  => '249922621110@c.us',
            'body'  => 'مبيعات اليوم',
        ])->assertOk()->assertJson(['status' => 'queued']);

        Queue::assertPushed(ForwardWhatsAppMessageToTenantJob::class, function (ForwardWhatsAppMessageToTenantJob $job) use ($tenant, $session) {
            return $job->tenantId === $tenant->id
                && $job->sessionId === $session->id
                && $job->senderPhone === '249922621110'
                && $job->messageText === 'مبيعات اليوم'
                && $job->messageId === 'msg_001';
        });

        // 2. رسالة مكررة
        $this->postJson($url, [
            'event' => 'onmessage',
            'type'  => 'chat',
            'id'    => 'msg_001',
            'from'  => '249922621110@c.us',
            'body'  => 'مبيعات اليوم',
        ])->assertOk()->assertJson(['status' => 'ignored_duplicate']);

        // 3. رقم غريب غير مسجل
        $this->postJson($url, [
            'event' => 'onmessage',
            'type'  => 'chat',
            'id'    => 'msg_stranger',
            'from'  => '249900000000@c.us',
            'body'  => 'مرحبا',
        ])->assertOk()->assertJson(['status' => 'ignored_unregistered_sender']);

        Queue::assertPushed(ForwardWhatsAppMessageToTenantJob::class, 1);
    }

    public function test_incoming_resolves_lid_via_sender_pn_and_api_fallback(): void
    {
        Queue::fake();
        Http::fake([
            'http://127.0.0.1:21465/api/main_bot/contact/pn-lid/*' => Http::response([
                'response' => [
                    'phoneNumber' => ['_serialized' => '249922621110@c.us'],
                ],
            ], 200),
        ]);

        $session  = $this->makeSession();
        $tenant   = $this->makeTenant();
        $phoneRow = $this->makePhone($tenant, $session);
        $url      = '/api/whatsapp-gateway/incoming/main_bot?token=' . $session->webhook_token;

        // الحالة أ: معرف @lid مع عدم وجود sender.pn -> استدعاء API وتخزين lid
        $this->postJson($url, [
            'event' => 'onmessage',
            'type'  => 'chat',
            'id'    => 'msg_lid_api',
            'from'  => '14829301928374@lid',
            'body'  => 'السيولة',
        ])->assertOk()->assertJson(['status' => 'queued']);

        $this->assertSame('14829301928374@lid', $phoneRow->fresh()->lid);

        Queue::assertPushed(ForwardWhatsAppMessageToTenantJob::class, function (ForwardWhatsAppMessageToTenantJob $job) {
            return $job->senderPhone === '249922621110'
                && $job->replyTo === '14829301928374@lid';
        });

        // الحالة ب: معرف @lid جديد مع وجود sender.pn مباشرة بدون استدعاء API
        $this->postJson($url, [
            'event'  => 'onmessage',
            'type'   => 'chat',
            'id'     => 'msg_lid_pn',
            'from'   => '998877665544@lid',
            'sender' => ['pn' => '249922621110@c.us'],
            'body'   => 'النواقص',
        ])->assertOk()->assertJson(['status' => 'queued']);

        $this->assertSame('998877665544@lid', $phoneRow->fresh()->lid);
        Http::assertSentCount(1);
    }

    public function test_multi_tenant_switch_command_changes_active_route(): void
    {
        Queue::fake();
        $session = $this->makeSession();
        $tenantA = $this->makeTenant(['code' => 'alpha', 'name' => 'ألفا']);
        $tenantB = $this->makeTenant(['code' => 'beta', 'name' => 'بيتا', 'webhook_url' => 'https://beta.example.com/api/whatsapp/webhook']);

        $rowA = $this->makePhone($tenantA, $session, ['is_active_context' => true]);
        $rowB = $this->makePhone($tenantB, $session, ['is_active_context' => false]);

        $url = '/api/whatsapp-gateway/incoming/main_bot?token=' . $session->webhook_token;

        // عرض الشركات
        $this->postJson($url, [
            'event' => 'onmessage',
            'type'  => 'chat',
            'id'    => 'sw_list',
            'from'  => '249922621110@c.us',
            'body'  => 'شركاتي',
        ])->assertOk()->assertJson(['status' => 'switch_handled']);

        // التبديل إلى الشركة الثانية
        $this->postJson($url, [
            'event' => 'onmessage',
            'type'  => 'chat',
            'id'    => 'sw_pick',
            'from'  => '249922621110@c.us',
            'body'  => 'تبديل 2',
        ])->assertOk()->assertJson(['status' => 'switch_handled']);

        $this->assertFalse($rowA->fresh()->is_active_context);
        $this->assertTrue($rowB->fresh()->is_active_context);

        // الاستعلام التالي يذهب إلى beta
        $this->postJson($url, [
            'event' => 'onmessage',
            'type'  => 'chat',
            'id'    => 'after_sw',
            'from'  => '249922621110@c.us',
            'body'  => 'مبيعات اليوم',
        ])->assertOk()->assertJson(['status' => 'queued']);

        Queue::assertPushed(ForwardWhatsAppMessageToTenantJob::class, function (ForwardWhatsAppMessageToTenantJob $job) use ($tenantB) {
            return $job->tenantId === $tenantB->id;
        });
    }

    public function test_incoming_enforces_per_phone_rate_limit(): void
    {
        Queue::fake();
        config()->set('services.whatsapp_gateway.rate_limit_per_minute', 2);

        $session = $this->makeSession();
        $tenant  = $this->makeTenant();
        $this->makePhone($tenant, $session);
        $url = '/api/whatsapp-gateway/incoming/main_bot?token=' . $session->webhook_token;

        $this->postJson($url, ['event' => 'onmessage', 'type' => 'chat', 'id' => 'rl_1', 'from' => '249922621110@c.us', 'body' => '1'])
            ->assertOk()->assertJson(['status' => 'queued']);
        $this->postJson($url, ['event' => 'onmessage', 'type' => 'chat', 'id' => 'rl_2', 'from' => '249922621110@c.us', 'body' => '2'])
            ->assertOk()->assertJson(['status' => 'queued']);
        $this->postJson($url, ['event' => 'onmessage', 'type' => 'chat', 'id' => 'rl_3', 'from' => '249922621110@c.us', 'body' => '3'])
            ->assertOk()->assertJson(['status' => 'ignored_rate_limited']);

        Queue::assertPushed(ForwardWhatsAppMessageToTenantJob::class, 2);
    }

    public function test_send_endpoint_enforces_auth_isolation_idempotency_and_reply_to_sanitization(): void
    {
        Queue::fake();
        $session = $this->makeSession();
        $tenantA = $this->makeTenant(['code' => 'tenant_a', 'webhook_secret' => 'secret_a']);
        $tenantB = $this->makeTenant(['code' => 'tenant_b', 'webhook_secret' => 'secret_b']);

        $this->makePhone($tenantA, $session, ['phone' => '249911111111', 'lid' => '111111@lid']);
        $this->makePhone($tenantB, $session, ['phone' => '249922222222', 'lid' => '222222@lid']);

        // 1. بدون مصادقة
        $this->postJson('/api/whatsapp-gateway/send', [
            'phone'   => '249911111111',
            'message' => 'test',
        ])->assertUnauthorized();

        // 2. عميل A يحاول الإرسال لرقم عميل B
        $this->withHeaders([
            'X-Tenant-Code'    => 'tenant_a',
            'X-Gateway-Secret' => 'secret_a',
        ])->postJson('/api/whatsapp-gateway/send', [
            'phone'   => '249922222222',
            'message' => 'hack',
        ])->assertForbidden();

        // 3. عميل A يحاول تمرير reply_to مزوّر -> يتم تجاهله واستخدام الرقم الأصلي
        $this->withHeaders([
            'X-Tenant-Code'    => 'tenant_a',
            'X-Gateway-Secret' => 'secret_a',
        ])->postJson('/api/whatsapp-gateway/send', [
            'phone'           => '249911111111',
            'message'         => 'تقرير المبيعات',
            'reply_to'        => '222222@lid',
            'idempotency_key' => 'idem_1',
        ])->assertStatus(202);

        Queue::assertPushed(SendGatewayWhatsAppMessageJob::class, function (SendGatewayWhatsAppMessageJob $job) {
            return $job->recipient === '249911111111';
        });

        // 4. تكرار نفس idempotency_key -> تجاهل
        $this->withHeaders([
            'X-Tenant-Code'    => 'tenant_a',
            'X-Gateway-Secret' => 'secret_a',
        ])->postJson('/api/whatsapp-gateway/send', [
            'phone'           => '249911111111',
            'message'         => 'تقرير المبيعات',
            'idempotency_key' => 'idem_1',
        ])->assertOk()->assertJson(['status' => 'ignored_duplicate']);

        // 5. تمرير reply_to مطابق لـ lid الحقيقي -> يُعتمد
        $this->withHeaders([
            'X-Tenant-Code'    => 'tenant_a',
            'X-Gateway-Secret' => 'secret_a',
        ])->postJson('/api/whatsapp-gateway/send', [
            'phone'           => '249911111111',
            'message'         => 'تقرير آخر',
            'reply_to'        => '111111@lid',
            'idempotency_key' => 'idem_2',
        ])->assertStatus(202);

        Queue::assertPushed(SendGatewayWhatsAppMessageJob::class, 2);
        Queue::assertPushed(SendGatewayWhatsAppMessageJob::class, function (SendGatewayWhatsAppMessageJob $job) {
            return $job->recipient === '111111@lid';
        });
    }

    public function test_forward_job_sends_headers_and_notifies_user_when_tenant_fails(): void
    {
        Queue::fake();
        Http::fake([
            'https://client1.example.com/api/whatsapp/webhook' => Http::response('Server Error', 500),
        ]);

        $session = $this->makeSession();
        $tenant  = $this->makeTenant();

        $job = new ForwardWhatsAppMessageToTenantJob(
            $tenant->id,
            $session->id,
            $session->name,
            '249922621110',
            '249922621110',
            'مبيعات اليوم',
            'm1'
        );
        $job->handle();

        Http::assertSent(function ($request) {
            return $request->header('X-Tenant-Code')[0] === 'client1'
                && $request->header('X-Gateway-Secret')[0] === 'tenant-secret-1'
                && $request['sender_phone'] === '249922621110'
                && $request['message'] === 'مبيعات اليوم';
        });

        Queue::assertPushed(SendGatewayWhatsAppMessageJob::class, function (SendGatewayWhatsAppMessageJob $fallbackJob) use ($session) {
            return $fallbackJob->sessionId === $session->id
                && $fallbackJob->simulateTyping === false
                && str_contains($fallbackJob->message, 'غير متاح حالياً');
        });

        Queue::assertPushed(\App\Jobs\SendGatewayTypingIndicatorJob::class, function (\App\Jobs\SendGatewayTypingIndicatorJob $typingJob) use ($session) {
            return $typingJob->sessionId === $session->id
                && $typingJob->recipient === '249922621110';
        });
    }

    public function test_typing_indicator_job_calls_driver_and_swallows_failures(): void
    {
        Http::fake([
            'http://127.0.0.1:21465/api/main_bot/start-typing' => Http::response('down', 500),
        ]);

        $session = $this->makeSession();
        (new \App\Jobs\SendGatewayTypingIndicatorJob($session->id, '249922621110'))->handle(app(WhatsAppDriverFactory::class));

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/start-typing')
            && $request['phone'] === '249922621110');
    }

    public function test_send_job_uses_without_overlapping_and_supports_lid_sending(): void
    {
        Http::fake([
            'http://127.0.0.1:21465/api/main_bot/send-message' => Http::response(['status' => true], 200),
        ]);

        $session = $this->makeSession();
        $job     = new SendGatewayWhatsAppMessageJob($session->id, '14829301928374@lid', 'مرحباً', false);

        $middleware = $job->middleware();
        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware[0]);

        $job->handle(app(WhatsAppDriverFactory::class));

        Http::assertSent(function ($request) {
            return $request['phone'] === '14829301928374@lid'
                && ($request['isLid'] ?? false) === true
                && $request['message'] === 'مرحباً';
        });
    }

    public function test_baileys_driver_parses_and_sends_and_checks_connection(): void
    {
        Http::fake([
            'http://127.0.0.1:8080/message/sendText/evo_bot' => Http::response(['key' => ['id' => '1']], 201),
            'http://127.0.0.1:8080/instance/connectionState/evo_bot' => Http::response(['instance' => ['state' => 'open']], 200),
        ]);

        $session = $this->makeSession([
            'name'       => 'evo_bot',
            'driver'     => WhatsAppGatewaySession::DRIVER_BAILEYS,
            'base_url'   => 'http://127.0.0.1:8080',
            'auth_token' => 'evo-api-key',
        ]);

        $driver = app(BaileysEvolutionDriver::class);
        $parsed = $driver->parseIncoming([
            'event' => 'messages.upsert',
            'data'  => [
                'key' => [
                    'id'           => 'evo_m1',
                    'fromMe'       => false,
                    'remoteJid'    => '5544332211@lid',
                    'remoteJidAlt' => '249922621110@s.whatsapp.net',
                ],
                'message' => [
                    'conversation' => 'السيولة',
                ],
            ],
        ]);

        $this->assertNotNull($parsed);
        $this->assertSame('249922621110', $parsed->phoneHint);
        $this->assertSame('5544332211@lid', $parsed->lid);
        $this->assertSame('السيولة', $parsed->text);

        $this->assertTrue($driver->sendMessage($session, '249922621110', 'تم', false));
        $status = $driver->checkConnection($session);
        $this->assertTrue($status['connected']);
        $this->assertSame('connected', $status['status']);

        Http::assertSent(fn ($request) => $request->header('apikey')[0] === 'evo-api-key');
    }

    public function test_client_webhook_and_response_service_work_with_gateway_contract(): void
    {
        Queue::fake();
        Http::fake([
            'https://wa-gateway.example.com/api/whatsapp-gateway/send' => Http::response(['status' => 'queued'], 202),
        ]);

        config()->set('services.whatsapp_client.gateway_url', 'https://wa-gateway.example.com/api/whatsapp-gateway/send');
        config()->set('services.whatsapp_client.tenant_code', 'client1');
        config()->set('services.whatsapp_client.gateway_secret', 'client-secret');
        config()->set('services.wppconnect.admin_phone', '');

        // رفض التوقيع الخاطئ
        $this->withHeaders([
            'X-Tenant-Code'    => 'client1',
            'X-Gateway-Secret' => 'wrong',
        ])->postJson('/api/whatsapp/webhook', [
            'message_id'   => 'c1',
            'sender_phone' => '249922621110',
            'message'      => 'مبيعات اليوم',
        ])->assertForbidden();

        // رفض كود شركة مختلف
        $this->withHeaders([
            'X-Tenant-Code'    => 'other_client',
            'X-Gateway-Secret' => 'client-secret',
        ])->postJson('/api/whatsapp/webhook', [
            'message_id'   => 'c1',
            'sender_phone' => '249922621110',
            'message'      => 'مبيعات اليوم',
        ])->assertForbidden();

        // قبول الطلب الموثوق
        $this->withHeaders([
            'X-Tenant-Code'    => 'client1',
            'X-Gateway-Secret' => 'client-secret',
        ])->postJson('/api/whatsapp/webhook', [
            'message_id'   => 'c1',
            'sender_phone' => '249922621110',
            'reply_to'     => '14829301928374@lid',
            'message'      => 'مبيعات اليوم',
        ])->assertOk();

        Queue::assertPushed(ProcessWhatsAppMessageJob::class, function (ProcessWhatsAppMessageJob $job) {
            return $job->senderPhone === '249922621110'
                && $job->replyTo === '14829301928374@lid'
                && $job->messageId === 'c1';
        });

        // خدمة الرد ترسل للبوابة بالترويسات الصحيحة
        $service = app(WhatsAppResponseService::class);
        $this->assertTrue($service->sendTextMessage('249922621110', 'ملخص المبيعات', '14829301928374@lid', 'c1'));

        Http::assertSent(function ($request) {
            return $request->url() === 'https://wa-gateway.example.com/api/whatsapp-gateway/send'
                && $request->header('X-Tenant-Code')[0] === 'client1'
                && $request->header('X-Gateway-Secret')[0] === 'client-secret'
                && $request['phone'] === '249922621110'
                && $request['reply_to'] === '14829301928374@lid'
                && $request['idempotency_key'] === 'c1';
        });
    }

    public function test_health_check_command_updates_status_and_alerts_on_disconnect(): void
    {
        config()->set('services.whatsapp_gateway.alert_telegram_bot_token', 'bot123');
        config()->set('services.whatsapp_gateway.alert_telegram_chat_id', '999');

        $session = $this->makeSession(['last_status' => 'connected']);

        Http::fake([
            'http://127.0.0.1:21465/api/main_bot/check-connection-session' => Http::sequence()
                ->push(['status' => false, 'message' => 'Disconnected'], 200)
                ->push(['status' => false, 'message' => 'Disconnected'], 200)
                ->push(['status' => true, 'message' => 'Connected'], 200),
            'https://api.telegram.org/botbot123/sendMessage' => Http::response(['ok' => true], 200),
        ]);

        // انقطاع أول -> تنبيه
        $this->artisan('wa-gateway:health-check')->assertSuccessful();
        $this->assertSame('disconnected', $session->fresh()->last_status);

        // انقطاع ثانٍ ضمن 30 دقيقة -> لا يكرر التنبيه
        $this->artisan('wa-gateway:health-check')->assertSuccessful();

        // تعافٍ -> تنبيه تعافٍ
        $this->artisan('wa-gateway:health-check')->assertSuccessful();
        $this->assertSame('connected', $session->fresh()->last_status);

        Http::assertSentCount(5); // 3 فحوصات + تنبيه انقطاع + تنبيه تعافٍ
    }

    public function test_manage_status_command_runs_cleanly(): void
    {
        $this->artisan('wa-gateway:manage', ['action' => 'status'])
            ->assertSuccessful();
    }
}
