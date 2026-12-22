<?php

namespace Tests\Feature;

use App\Jobs\ProcessWhatsAppMessageJob;
use App\Models\Account;
use App\Models\Category;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsAppGatewaySession;
use App\Models\WhatsAppGatewayTenant;
use App\Services\LicenseService;
use App\Services\WhatsApp\AI\GeminiAiProvider;
use App\Services\WhatsApp\DocumentTextExtractorService;
use App\Services\WhatsApp\IntentParsingService;
use App\Services\WhatsApp\PendingActionStoreService;
use App\Services\WhatsApp\WhatsAppResponseService;
use App\Services\WhatsAppGateway\Drivers\BaileysEvolutionDriver;
use App\Services\WhatsAppGateway\Drivers\WppConnectDriver;
use App\Services\WhatsAppGateway\GatewayMediaStoreService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use ZipArchive;

class WhatsAppMultimodalAndAiModesTest extends TestCase
{
    use DatabaseTransactions;

    protected Store $store;
    protected Customer $customer;
    protected Item $item;
    protected ItemUnit $itemUnit;
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        config()->set('services.whatsapp_gateway.enabled', true);
        config()->set('services.wppconnect.admin_phone', '');
        config()->set('services.whatsapp_client.tenant_code', 'tenant_alpha');
        config()->set('services.whatsapp_client.gateway_secret', 'secret-alpha-123');
        config()->set('services.whatsapp_client.gateway_url', 'https://gw.example.test/api/whatsapp-gateway/send');
        config()->set('services.deepseek.key', 'ds-test-key');
        config()->set('services.deepseek.url', 'https://api.deepseek.com/chat/completions');
        config()->set('services.gemini.key', 'gm-test-key');
        config()->set('services.gemini.model', 'gemini-3.5-flash-lite');
        config()->set('services.gemini.url', 'https://generativelanguage.googleapis.com/v1beta/interactions');

        $licenseMock = $this->mock(LicenseService::class);
        $licenseMock->shouldReceive('getStatus')->andReturn([
            'is_read_only' => false,
            'message'      => 'Active',
        ]);
        $licenseMock->shouldReceive('ensureActiveLicense')->andReturnNull();

        foreach (['sale.draft', 'sale.create', 'purchase.draft', 'purchase.confirm', 'item.view', 'item.create', 'item.update', 'customer.view'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'api']);
        }

        $inventoryAccount = Account::firstOrCreate(
            ['code' => Account::CODE_INVENTORY],
            ['name' => 'المخزون', 'type' => 'system', 'nature' => 'debit', 'opening_balance' => 0, 'current_balance' => 0]
        );
        $arAccount = Account::firstOrCreate(
            ['code' => Account::CODE_CUSTOMERS],
            ['name' => 'العملاء', 'type' => 'customer', 'nature' => 'debit', 'opening_balance' => 0, 'current_balance' => 0]
        );

        $this->store = Store::query()->create([
            'name'            => 'المخزن الرئيسي اختبار وسائط',
            'location'        => 'الخرطوم',
            'account_id'      => $inventoryAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $unit = Unit::query()->create(['name' => 'علبة اختبار']);
        $cat  = Category::query()->create(['name' => 'أدوية اختبار وسائط']);

        $this->item = Item::create([
            'name'         => 'أوجمنتين 1000',
            'item_type'    => 'product',
            'category_id'  => $cat->id,
            'base_unit_id' => $unit->id,
            'is_active'    => true,
        ]);

        $this->itemUnit = ItemUnit::create([
            'item_id'           => $this->item->id,
            'unit_id'           => $unit->id,
            'conversion_factor' => 1,
            'cost'              => 1000,
            'price'             => 1500,
        ]);

        ItemStock::create([
            'item_id'          => $this->item->id,
            'store_id'         => $this->store->id,
            'current_quantity' => 50,
        ]);

        $this->customer = Customer::create([
            'name'            => 'صيدلية الأمل الكبرى',
            'phone'           => '249911000111',
            'account_id'      => $arAccount->id,
            'credit_limit'    => 1000000,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $leafCenter = CostCenter::query()->where('is_active', true)->get()->first(fn ($c) => !$c->hasChildren());
        $this->user = User::create([
            'full_name'      => 'مندوب الاختبار',
            'username'       => 'wa_mm_rep_' . uniqid(),
            'password'       => bcrypt('secret123'),
            'phone'          => '249912345678',
            'store_id'       => $this->store->id,
            'cost_center_id' => $leafCenter?->id,
            'is_active'      => true,
        ]);
        $this->user->givePermissionTo(['sale.draft', 'sale.create', 'item.view']);
    }

    public function test_three_ai_modes_route_correctly(): void
    {
        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode(['intent' => 'sales_report', 'period' => 'today'])]]],
            ], 200),
            'generativelanguage.googleapis.com/*' => Http::response([
                'outputs' => [['type' => 'text', 'text' => json_encode(['intent' => 'expenses_summary', 'period' => 'today'])]],
            ], 200),
        ]);

        // 1. deepseek mode
        config()->set('services.whatsapp_ai.mode', 'deepseek');
        $parser = app(IntentParsingService::class);
        $this->assertSame('sales_report', $parser->parseIntent('اعرض لي تقرير المبيعات لو سمحت', '249912345678')['intent']);

        // 2. deepseek rejects audio politely without hitting Gemini
        $audioRes = $parser->parseIntent('', '249912345678', [
            'category'  => 'audio',
            'mime_type' => 'audio/ogg; codecs=opus',
            'filename'  => 'voice.ogg',
            'path'      => __FILE__,
        ]);
        $this->assertSame('unsupported_media', $audioRes['intent']);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'generativelanguage.googleapis.com'));

        // 3. gemini mode routes text directly to Gemini
        config()->set('services.whatsapp_ai.mode', 'gemini');
        $this->assertSame('expenses_summary', $parser->parseIntent('كم صرفنا على الكهرباء؟', '249912345678')['intent']);
    }

    public function test_hybrid_mode_falls_back_to_gemini_when_deepseek_fails(): void
    {
        config()->set('services.whatsapp_ai.mode', 'hybrid');
        config()->set('services.whatsapp_ai.fallback', true);

        Http::fake([
            'api.deepseek.com/*' => Http::response(['error' => 'server error'], 500),
            'generativelanguage.googleapis.com/*' => Http::response([
                'outputs' => [['type' => 'text', 'text' => json_encode(['intent' => 'low_stock', 'branch' => 'all'])]],
            ], 200),
        ]);

        $parser = app(IntentParsingService::class);
        $fallbackRes = $parser->parseIntent('ما هي الأصناف الناقصة عندنا؟', '249912345678');
        $this->assertSame('low_stock', $fallbackRes['intent']);
    }

    public function test_gemini_provider_cleans_opus_mime_and_omits_temperature(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'outputs' => [[
                    'type' => 'text',
                    'text' => json_encode([
                        'intent'        => 'create_sale_draft',
                        'customer_name' => 'صيدلية الأمل',
                        'transcript'    => 'فاتورة لصيدلية الأمل 5 أوجمنتين',
                        'items'         => [['name' => 'أوجمنتين', 'qty' => 5, 'unit' => 'علبة']],
                    ]),
                ]],
            ], 200),
        ]);

        $provider = app(GeminiAiProvider::class);
        $result = $provider->parse('system', 'user', [
            'category'  => 'audio',
            'mime_type' => 'audio/ogg; codecs=opus',
            'contents'  => 'fake-ogg-bytes',
        ], 2500);

        $this->assertSame('create_sale_draft', $result['intent']);
        Http::assertSent(function ($request) {
            $body = $request->data();
            $hasNoTemp = !isset($body['generation_config']['temperature']);
            $thinkingLow = ($body['generation_config']['thinking_level'] ?? '') === 'low';
            $minTokens = ($body['generation_config']['max_output_tokens'] ?? 0) >= 4096;
            $audioPart = $body['input'][1] ?? [];

            return $request->hasHeader('Api-Revision', GeminiAiProvider::API_REVISION)
                && $hasNoTemp
                && $thinkingLow
                && $minTokens
                && ($audioPart['type'] ?? '') === 'audio'
                && ($audioPart['mime_type'] ?? '') === 'audio/ogg';
        });
    }

    public function test_docx_extractor_reads_paragraphs_and_tables_safely(): void
    {
        $tmpDocx = tempnam(sys_get_temp_dir(), 'wa_docx_') . '.docx';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmpDocx, ZipArchive::CREATE) === true);

        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p><w:r><w:t>طلبية صيدلية الأمل الكبرى</w:t></w:r></w:p>
    <w:tbl>
      <w:tr>
        <w:tc><w:p><w:r><w:t>أوجمنتين 1000</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>5</w:t></w:r></w:p></w:tc>
      </w:tr>
    </w:tbl>
  </w:body>
</w:document>
XML;
        $zip->addFromString('word/document.xml', $xml);
        $zip->close();

        try {
            $extractor = app(DocumentTextExtractorService::class);
            $text = $extractor->extract(
                $tmpDocx,
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'order.docx'
            );

            $this->assertNotNull($text);
            $this->assertStringContainsString('طلبية صيدلية الأمل الكبرى', $text);
            $this->assertStringContainsString('أوجمنتين 1000 | 5', $text);
        } finally {
            @unlink($tmpDocx);
        }
    }

    public function test_gateway_media_endpoint_is_single_use_and_tenant_isolated(): void
    {
        Storage::fake('local');

        $tenantA = WhatsAppGatewayTenant::create([
            'name'           => 'Company A',
            'code'           => 'comp_a',
            'webhook_url'    => 'https://a.example.test/webhook',
            'webhook_secret' => 'sec_a',
            'is_active'      => true,
        ]);

        $tenantB = WhatsAppGatewayTenant::create([
            'name'           => 'Company B',
            'code'           => 'comp_b',
            'webhook_url'    => 'https://b.example.test/webhook',
            'webhook_secret' => 'sec_b',
            'is_active'      => true,
        ]);

        $store  = app(GatewayMediaStoreService::class);
        $stored = $store->storeTemporary($tenantA->id, 'binary-pdf-data', 'application/pdf', 'invoice.pdf');
        $this->assertArrayHasKey('token', $stored);

        // Tenant B cannot access Tenant A's media
        $this->withHeaders([
            'X-Tenant-Code'    => $tenantB->code,
            'X-Gateway-Secret' => $tenantB->webhook_secret,
        ])->get("/api/whatsapp-gateway/media/{$stored['token']}")
            ->assertNotFound();

        // Tenant A downloads once successfully
        $res = $this->withHeaders([
            'X-Tenant-Code'    => $tenantA->code,
            'X-Gateway-Secret' => $tenantA->webhook_secret,
        ])->get("/api/whatsapp-gateway/media/{$stored['token']}");

        $res->assertOk();
        $this->assertSame('binary-pdf-data', $res->getContent());

        // Second attempt fails (one-time token + file deleted)
        $this->withHeaders([
            'X-Tenant-Code'    => $tenantA->code,
            'X-Gateway-Secret' => $tenantA->webhook_secret,
        ])->get("/api/whatsapp-gateway/media/{$stored['token']}")
            ->assertNotFound();
    }

    public function test_drivers_parse_voice_and_document_messages_without_text(): void
    {
        $wpp = new WppConnectDriver();
        $wppMsg = $wpp->parseIncoming([
            'event'    => 'onmessage',
            'type'     => 'ptt',
            'id'       => 'wpp_audio_1',
            'from'     => '249912345678@c.us',
            'mimetype' => 'audio/ogg; codecs=opus',
            'size'     => 10240,
            'body'     => 'RAW_BASE64_IGNORED',
        ]);
        $this->assertNotNull($wppMsg);
        $this->assertSame('', $wppMsg->text);
        $this->assertSame('audio', $wppMsg->media['category']);

        $baileys = new BaileysEvolutionDriver();
        $baileysMsg = $baileys->parseIncoming([
            'event' => 'messages.upsert',
            'data'  => [
                'key' => [
                    'id'        => 'evo_pdf_1',
                    'remoteJid' => '249912345678@s.whatsapp.net',
                    'fromMe'    => false,
                ],
                'message' => [
                    'documentMessage' => [
                        'mimetype' => 'application/pdf',
                        'fileName' => 'order.pdf',
                        'caption'  => 'فاتورة مطلوبة',
                    ],
                ],
            ],
        ]);
        $this->assertNotNull($baileysMsg);
        $this->assertSame('فاتورة مطلوبة', $baileysMsg->text);
        $this->assertSame('pdf', $baileysMsg->media['category']);
    }

    public function test_client_webhook_accepts_media_without_text(): void
    {
        Queue::fake();

        $this->withHeaders([
            'X-Tenant-Code'    => 'tenant_alpha',
            'X-Gateway-Secret' => 'secret-alpha-123',
        ])->postJson('/api/whatsapp/webhook', [
            'message_id'   => 'msg_audio_01',
            'sender_phone' => '249912345678',
            'message'      => '',
            'media'        => [
                'download_url' => 'https://gw.example.test/api/whatsapp-gateway/media/abc',
                'category'     => 'audio',
                'mime_type'    => 'audio/ogg',
                'filename'     => 'voice.ogg',
                'size'         => 5000,
            ],
        ])->assertOk()->assertJson(['status' => 'success']);

        Queue::assertPushed(ProcessWhatsAppMessageJob::class, function ($job) {
            return $job->media !== null && $job->media['category'] === 'audio';
        });
    }

    public function test_fuzzy_voice_match_triggers_preview_and_atomic_confirm(): void
    {
        $sentMessages = [];
        $mockWa = $this->mock(WhatsAppResponseService::class);
        $mockWa->shouldReceive('sendTextMessage')->andReturnUsing(function ($phone, $text) use (&$sentMessages) {
            $sentMessages[] = $text;
            return true;
        });

        $mockParser = $this->mock(IntentParsingService::class);
        $mockParser->shouldReceive('parseIntent')->once()->andReturn([
            'intent'                 => 'create_sale_draft',
            'customer_name'          => 'صيدلية الأمل',
            'payment_type'           => 'credit',
            'transcript'             => 'اعمل لي فاتورة لصيدلية الأمل أربعة اوقمنتين',
            'items'                  => [['name' => 'اوقمنتين 1000', 'qty' => 4, 'unit' => 'علبة']],
            '_input_source'          => 'audio',
            '_requires_confirmation' => true,
        ]);

        // Step 1: Preview sent, NO sale created yet
        $job1 = new ProcessWhatsAppMessageJob('249912345678', '', 'm1', '249912345678');
        app()->call([$job1, 'handle']);

        $this->assertSame(0, Sale::where('customer_id', $this->customer->id)->count());
        $this->assertStringContainsString('تأكيد', $sentMessages[0]);
        $this->assertStringContainsString('أوجمنتين 1000', $sentMessages[0]);
        $this->assertTrue(app(PendingActionStoreService::class)->has('249912345678'));

        // Step 2: Confirm creates exactly ONE draft
        $job2 = new ProcessWhatsAppMessageJob('249912345678', 'تأكيد', 'm2', '249912345678');
        app()->call([$job2, 'handle']);

        $this->assertSame(1, Sale::where('customer_id', $this->customer->id)->where('status', Sale::STATUS_DRAFT)->count());
        $this->assertStringContainsString('تم إنشاء مسودة فاتورة مبيعات بنجاح', $sentMessages[1]);
        $this->assertFalse(app(PendingActionStoreService::class)->has('249912345678'));

        // Step 3: Duplicate confirm does NOT create a second sale
        $mockParser->shouldReceive('parseIntent')->once()->andReturn(['intent' => 'unknown']);
        $job3 = new ProcessWhatsAppMessageJob('249912345678', 'تأكيد', 'm3', '249912345678');
        app()->call([$job3, 'handle']);

        $this->assertSame(1, Sale::where('customer_id', $this->customer->id)->count());
    }

    public function test_unlinked_sender_with_media_is_blocked_before_download(): void
    {
        Http::fake();

        $sentMessages = [];
        $mockWa = $this->mock(WhatsAppResponseService::class);
        $mockWa->shouldReceive('sendTextMessage')->andReturnUsing(function ($phone, $text) use (&$sentMessages) {
            $sentMessages[] = $text;
            return true;
        });

        $job = new ProcessWhatsAppMessageJob(
            '249900000000',
            '',
            'm_unauth',
            '249900000000',
            [
                'download_url' => 'https://gw.example.test/api/whatsapp-gateway/media/should-not-hit',
                'category'     => 'audio',
                'mime_type'    => 'audio/ogg',
                'filename'     => 'voice.ogg',
                'size'         => 1000,
            ]
        );
        app()->call([$job, 'handle']);

        Http::assertNothingSent();
        $this->assertStringContainsString('غير مرتبط بحساب مستخدم', $sentMessages[0]);
    }

    public function test_wppconnect_defaults_missing_mimetype_for_voice_and_image(): void
    {
        $wpp = new WppConnectDriver();

        $voice = $wpp->parseIncoming([
            'event' => 'onmessage',
            'type'  => 'ptt',
            'id'    => 'wpp_ptt_no_mime',
            'from'  => '249912345678@c.us',
        ]);
        $this->assertNotNull($voice);
        $this->assertSame('audio/ogg', $voice->media['mime_type']);
        $this->assertSame('voice.ogg', $voice->media['filename']);

        $image = $wpp->parseIncoming([
            'event' => 'onmessage',
            'type'  => 'image',
            'id'    => 'wpp_img_no_mime',
            'from'  => '249912345678@c.us',
        ]);
        $this->assertNotNull($image);
        $this->assertSame('image/jpeg', $image->media['mime_type']);
        $this->assertSame('image.jpg', $image->media['filename']);
    }

    public function test_client_webhook_rejects_ssrf_media_url_from_untrusted_host(): void
    {
        Queue::fake();

        $this->withHeaders([
            'X-Tenant-Code'    => 'tenant_alpha',
            'X-Gateway-Secret' => 'secret-alpha-123',
        ])->postJson('/api/whatsapp/webhook', [
            'message_id'   => 'msg_ssrf_01',
            'sender_phone' => '249912345678',
            'message'      => '',
            'media'        => [
                'download_url' => 'https://evil.attacker.example/secret',
                'category'     => 'audio',
                'mime_type'    => 'audio/ogg',
                'filename'     => 'voice.ogg',
                'size'         => 1000,
            ],
        ])->assertOk()->assertJson(['status' => 'ignored_empty_message']);

        Queue::assertNothingPushed();
    }

    public function test_gateway_media_store_discard_and_purge_prevent_disk_leak(): void
    {
        Storage::fake('local');

        $store  = app(GatewayMediaStoreService::class);
        $stored = $store->storeTemporary(99, 'temp-bytes', 'application/pdf', 'doc.pdf');
        $this->assertArrayHasKey('token', $stored);
        $this->assertCount(1, Storage::disk('local')->files(GatewayMediaStoreService::TMP_DIR));

        $store->discard($stored['token']);
        $this->assertCount(0, Storage::disk('local')->files(GatewayMediaStoreService::TMP_DIR));
        $this->assertNull($store->consumeForTenant($stored['token'], 99));
    }

    public function test_gemini_provider_parses_live_interactions_steps_model_output_shape(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'id'           => 'v1_test',
                'status'       => 'completed',
                'service_tier' => 'standard',
                'object'       => 'interaction',
                'model'        => 'gemini-3.5-flash-lite',
                'steps'        => [
                    ['signature' => 'sig...', 'type' => 'thought'],
                    [
                        'type'    => 'model_output',
                        'content' => [
                            ['type' => 'text', 'text' => json_encode(['intent' => 'sales_report', 'period' => 'today'])],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $provider = app(GeminiAiProvider::class);
        $result   = $provider->parse('system', 'مبيعات اليوم');

        $this->assertSame('sales_report', $result['intent']);
        $this->assertSame('today', $result['period']);
    }

    public function test_image_without_customer_prompts_and_completes_on_followup_reply(): void
    {
        $sentMessages = [];
        $mockWa = $this->mock(WhatsAppResponseService::class);
        $mockWa->shouldReceive('sendTextMessage')->andReturnUsing(function ($phone, $text) use (&$sentMessages) {
            $sentMessages[] = $text;
            return true;
        });

        // AI is called ONLY ONCE (for the initial attachment), NOT for the follow-up customer name or confirm!
        $mockParser = $this->mock(IntentParsingService::class);
        $mockParser->shouldReceive('parseIntent')->once()->andReturn([
            'intent'                 => 'create_sale_draft',
            'customer_name'          => null,
            'payment_type'           => null,
            'items'                  => [['name' => 'أوجمنتين 1000', 'qty' => 3, 'unit' => 'علبة']],
            '_input_source'          => 'image',
            '_requires_confirmation' => true,
        ]);

        // Step 1: Attachment with items only -> bot asks for customer
        $job1 = new ProcessWhatsAppMessageJob('249912345678', '', 'm_img_1', '249912345678');
        app()->call([$job1, 'handle']);

        $this->assertStringContainsString('الفاتورة دي لمنو', $sentMessages[0]);
        $this->assertSame(0, Sale::where('customer_id', $this->customer->id)->count());

        // Step 2: User sends customer name + payment type in a separate message (0 AI tokens)
        $job2 = new ProcessWhatsAppMessageJob('249912345678', 'دي لصيدلية الأمل الكبرى كاش', 'm_img_2', '249912345678');
        app()->call([$job2, 'handle']);

        $this->assertStringContainsString('معاينة مسودة فاتورة', $sentMessages[1]);
        $this->assertStringContainsString('نقدي', $sentMessages[1]);
        $this->assertStringContainsString('يمكن للمحاسب تعديل', $sentMessages[1]);
        $this->assertSame(0, Sale::where('customer_id', $this->customer->id)->count());

        // Step 3: User confirms -> draft saved as cash
        $job3 = new ProcessWhatsAppMessageJob('249912345678', 'تأكيد', 'm_img_3', '249912345678');
        app()->call([$job3, 'handle']);

        $sale = Sale::where('customer_id', $this->customer->id)->first();
        $this->assertNotNull($sale);
        $this->assertSame(Sale::STATUS_DRAFT, $sale->status);
        $this->assertSame('cash', $sale->payment_type);
    }

    public function test_help_menu_announces_multimodal_capability_when_gemini_enabled(): void
    {
        config()->set('services.whatsapp_ai.mode', 'gemini');
        config()->set('services.gemini.key', 'gm-test-key');

        $handler = app(\App\Services\WhatsApp\Handlers\HelpQueryHandler::class);
        $reply   = $handler->handle(['intent' => 'help_menu', 'user' => $this->user]);

        $this->assertStringContainsString('رسالة صوتية', $reply);
        $this->assertStringContainsString('PDF', $reply);
    }

    public function test_purchase_draft_preview_and_confirm_saves_draft_without_pricing_or_stock_effects(): void
    {
        $apAccount = Account::firstOrCreate(
            ['code' => Account::CODE_SUPPLIERS],
            ['name' => 'الموردون', 'type' => 'supplier', 'nature' => 'credit', 'opening_balance' => 0, 'current_balance' => 0]
        );
        $supplier = Supplier::create([
            'name'            => 'شركة النيل للأدوية',
            'phone'           => '249922000222',
            'account_id'      => $apAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $this->user->givePermissionTo(['purchase.draft']);
        $stockBefore = (float) ItemStock::where('item_id', $this->item->id)->where('store_id', $this->store->id)->value('current_quantity');

        $sentMessages = [];
        $mockWa = $this->mock(WhatsAppResponseService::class);
        $mockWa->shouldReceive('sendTextMessage')->andReturnUsing(function ($phone, $text) use (&$sentMessages) {
            $sentMessages[] = $text;
            return true;
        });

        $mockParser = $this->mock(IntentParsingService::class);
        $mockParser->shouldReceive('parseIntent')->once()->andReturn([
            'intent'                 => 'create_purchase_draft',
            'supplier_name'          => 'شركة النيل',
            'payment_type'           => 'credit',
            'currency_code'          => 'USD',
            'items'                  => [
                ['name' => 'أوجمنتين 1000', 'qty' => 10, 'unit' => 'علبة', 'unit_cost' => 12.5, 'batch_number' => 'B-2026', 'expiry_date' => '2028-05-01'],
                ['name' => 'صنف جديد غير مسجل', 'qty' => 5, 'unit' => 'علبة', 'unit_cost' => 8],
            ],
            '_input_source'          => 'pdf',
            '_requires_confirmation' => true,
        ]);

        $job1 = new ProcessWhatsAppMessageJob('249912345678', '', 'm_pur_1', '249912345678');
        app()->call([$job1, 'handle']);

        $this->assertSame(0, Purchase::where('supplier_id', $supplier->id)->count());
        $this->assertStringContainsString('مسودة فاتورة مشتريات', $sentMessages[0]);
        $this->assertStringContainsString('USD', $sentMessages[0]);
        $this->assertStringContainsString('صنف جديد غير مسجل', $sentMessages[0]);

        $job2 = new ProcessWhatsAppMessageJob('249912345678', 'تأكيد', 'm_pur_2', '249912345678');
        app()->call([$job2, 'handle']);

        $purchase = Purchase::where('supplier_id', $supplier->id)->first();
        $this->assertNotNull($purchase);
        $this->assertSame(Purchase::STATUS_DRAFT, $purchase->status);
        $this->assertFalse((bool) $purchase->update_pricing);
        $this->assertNull($purchase->journal_entry_id);
        $this->assertStringContainsString('صنف جديد غير مسجل', (string) $purchase->notes);
        $this->assertSame($stockBefore, (float) ItemStock::where('item_id', $this->item->id)->where('store_id', $this->store->id)->value('current_quantity'));
    }

    public function test_ambiguous_draft_skips_question_for_sales_rep_and_asks_dual_permission_manager(): void
    {
        $apAccount = Account::firstOrCreate(
            ['code' => Account::CODE_SUPPLIERS],
            ['name' => 'الموردون', 'type' => 'supplier', 'nature' => 'credit', 'opening_balance' => 0, 'current_balance' => 0]
        );
        Supplier::create([
            'name'            => 'شركة النيل للأدوية',
            'phone'           => '249922000333',
            'account_id'      => $apAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $sentMessages = [];
        $mockWa = $this->mock(WhatsAppResponseService::class);
        $mockWa->shouldReceive('sendTextMessage')->andReturnUsing(function ($phone, $text) use (&$sentMessages) {
            $sentMessages[] = $text;
            return true;
        });

        // 1. Sales-only user: NOT asked sale vs purchase, routed directly to sale!
        $mockParser = $this->mock(IntentParsingService::class);
        $mockParser->shouldReceive('parseIntent')->twice()->andReturn([
            'intent'                 => 'create_draft_ambiguous',
            'party_name'             => null,
            'items'                  => [['name' => 'أوجمنتين 1000', 'qty' => 2, 'unit' => 'علبة']],
            '_input_source'          => 'image',
            '_requires_confirmation' => true,
        ]);

        $repJob = new ProcessWhatsAppMessageJob('249912345678', '', 'm_amb_rep', '249912345678');
        app()->call([$repJob, 'handle']);
        $this->assertStringContainsString('الفاتورة دي لمنو', $sentMessages[0]);
        $this->assertStringNotContainsString('مشتريات', $sentMessages[0]);

        app(PendingActionStoreService::class)->forget('249912345678');
        app(\App\Services\WhatsApp\WhatsAppDraftSessionService::class)->forget('249912345678');

        // 2. Dual-permission user: asked once, replies "مشتريات شركة النيل آجل" -> switches to purchase preview (0 AI tokens)!
        $this->user->givePermissionTo(['purchase.draft']);
        $mgrJob1 = new ProcessWhatsAppMessageJob('249912345678', '', 'm_amb_mgr_1', '249912345678');
        app()->call([$mgrJob1, 'handle']);
        $this->assertStringContainsString('مبيعات', $sentMessages[1]);
        $this->assertStringContainsString('مشتريات', $sentMessages[1]);

        $mgrJob2 = new ProcessWhatsAppMessageJob('249912345678', 'مشتريات شركة النيل آجل', 'm_amb_mgr_2', '249912345678');
        app()->call([$mgrJob2, 'handle']);
        $this->assertStringContainsString('معاينة مسودة فاتورة مشتريات', $sentMessages[2]);
        $this->assertStringContainsString('شركة النيل للأدوية', $sentMessages[2]);

        // 3. Instant switch from purchase preview to sale preview with 0 AI tokens!
        $mgrJob3 = new ProcessWhatsAppMessageJob('249912345678', 'مبيعات صيدلية الأمل الكبرى كاش', 'm_amb_mgr_3', '249912345678');
        app()->call([$mgrJob3, 'handle']);
        $this->assertStringContainsString('معاينة مسودة فاتورة', $sentMessages[3]);
        $this->assertStringContainsString('صيدلية الأمل الكبرى', $sentMessages[3]);
        $this->assertStringContainsString('نقدي', $sentMessages[3]);
    }

    public function test_catalog_matcher_handles_bilingual_reordered_units_numbers_and_cache_invalidation(): void
    {
        $unit = Unit::query()->create(['name' => 'زجاجة']);
        $cat  = Category::query()->create(['name' => 'كوزماتيك اختبار']);

        $engDrug = Item::create([
            'name'         => 'Augmentin 1g Tab',
            'item_type'    => 'product',
            'category_id'  => $cat->id,
            'base_unit_id' => $unit->id,
            'is_active'    => true,
        ]);

        $panadol = Item::create([
            'name'         => 'بنادول إكسترا 500 مجم',
            'item_type'    => 'product',
            'category_id'  => $cat->id,
            'base_unit_id' => $unit->id,
            'is_active'    => true,
        ]);

        $nivea200 = Item::create([
            'name'         => 'Nivea Soft Cream 200ml',
            'item_type'    => 'product',
            'category_id'  => $cat->id,
            'base_unit_id' => $unit->id,
            'is_active'    => true,
        ]);

        $nivea400 = Item::create([
            'name'         => 'Nivea Soft Cream 400ml',
            'item_type'    => 'product',
            'category_id'  => $cat->id,
            'base_unit_id' => $unit->id,
            'is_active'    => true,
        ]);

        $matcher = app(\App\Services\WhatsApp\WhatsAppCatalogMatcherService::class);

        // 1. Arabic query matched to English catalog item via alt_name + unit normalization (1 جم -> 1 g)
        $res1 = $matcher->findItem('أوجمنتين 1 جم', 'Augmentin 1g');
        $this->assertSame($engDrug->id, $res1['match']?->id);

        // 2. Reordered Arabic words + Indic digits
        $res2 = $matcher->findItem('بنادول ٥٠٠ اكسترا');
        $this->assertSame($panadol->id, $res2['match']?->id);

        // 3. Size/concentration disambiguation (400ml must NOT pick 200ml!)
        $res3 = $matcher->findItem('كريم نيفيا 400 مل', 'Nivea 400 ml');
        $this->assertSame($nivea400->id, $res3['match']?->id);
        $res4 = $matcher->findItem('كريم نيفيا 200 مل', 'Nivea 200 ml');
        $this->assertSame($nivea200->id, $res4['match']?->id);

        // 4. Adding a brand-new item invalidates cached index automatically via Item::saved event
        $newItem = Item::create([
            'name'         => 'CeraVe Hydrating Cleanser 236ml',
            'item_type'    => 'product',
            'category_id'  => $cat->id,
            'base_unit_id' => $unit->id,
            'is_active'    => true,
        ]);

        $res5 = $matcher->findItem('غسول سيرافي 236 مل', 'CeraVe Cleanser 236ml');
        $this->assertSame($newItem->id, $res5['match']?->id);
    }

    public function test_open_draft_session_merges_multiple_voice_notes_preserves_mid_session_query_and_protects_conflict(): void
    {
        $apAccount = Account::firstOrCreate(
            ['code' => Account::CODE_SUPPLIERS],
            ['name' => 'الموردون', 'type' => 'supplier', 'nature' => 'credit', 'opening_balance' => 0, 'current_balance' => 0]
        );
        $supplier = Supplier::create([
            'name'            => 'شركة النيل للأدوية',
            'phone'           => '249922000444',
            'account_id'      => $apAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $unit = Unit::query()->create(['name' => 'شريط جلسة']);
        $cat  = Category::query()->create(['name' => 'أدوية جلسة']);
        $item2 = Item::create([
            'name'         => 'بنادول إكسترا',
            'item_type'    => 'product',
            'category_id'  => $cat->id,
            'base_unit_id' => $unit->id,
            'is_active'    => true,
        ]);
        ItemUnit::create([
            'item_id'           => $item2->id,
            'unit_id'           => $unit->id,
            'conversion_factor' => 1,
            'cost'              => 500,
            'price'             => 750,
        ]);

        $this->user->givePermissionTo(['purchase.draft']);

        $sentMessages = [];
        $mockWa = $this->mock(WhatsAppResponseService::class);
        $mockWa->shouldReceive('sendTextMessage')->andReturnUsing(function ($phone, $text) use (&$sentMessages) {
            $sentMessages[] = $text;
            return true;
        });

        $mockParser = $this->mock(IntentParsingService::class);
        // Voice 1: purchase items without supplier
        $mockParser->shouldReceive('parseIntent')->once()->andReturn([
            'intent'                 => 'create_purchase_draft',
            'supplier_name'          => null,
            'items'                  => [['name' => 'أوجمنتين 1000', 'qty' => 5, 'unit' => 'علبة', 'unit_cost' => 1000]],
            '_input_source'          => 'audio',
            '_requires_confirmation' => true,
        ]);
        // Voice 2: adds supplier + second item (merged into open session!)
        $mockParser->shouldReceive('parseIntent')->once()->andReturn([
            'intent'                 => 'create_purchase_draft',
            'supplier_name'          => 'شركة النيل',
            'payment_type'           => 'credit',
            'items'                  => [['name' => 'بنادول إكسترا', 'qty' => 3, 'unit' => 'شريط جلسة', 'unit_cost' => 500]],
            '_input_source'          => 'audio',
            '_requires_confirmation' => true,
        ]);
        // Mid-session read query (0-token quick pattern or AI)
        $mockParser->shouldReceive('parseIntent')->once()->andReturn([
            'intent'    => 'rep_item_inquiry',
            'item_name' => 'بنادول إكسترا',
        ]);
        // Conflicting supplier attempt
        $mockParser->shouldReceive('parseIntent')->once()->andReturn([
            'intent'                 => 'create_purchase_draft',
            'supplier_name'          => 'مورد آخر مختلف',
            'items'                  => [['name' => 'أوجمنتين 1000', 'qty' => 1, 'unit' => 'علبة']],
            '_requires_confirmation' => true,
        ]);

        // 1. First message opens session
        app()->call([new ProcessWhatsAppMessageJob('249912345678', 'أضف 5 أوجمنتين مشتريات', 's1', '249912345678'), 'handle']);
        $this->assertStringContainsString('من ياتو مورد', $sentMessages[0]);

        // 2. Second message merges item + attaches supplier
        app()->call([new ProcessWhatsAppMessageJob('249912345678', 'دي من شركة النيل وزود 3 بنادول', 's2', '249912345678'), 'handle']);
        $this->assertStringContainsString('زدت 1 صنف', $sentMessages[1]);
        $this->assertStringContainsString('أوجمنتين 1000', $sentMessages[1]);
        $this->assertStringContainsString('بنادول إكسترا', $sentMessages[1]);

        // 3. Mid-session inquiry answers WITHOUT losing the open session
        app()->call([new ProcessWhatsAppMessageJob('249912345678', 'سعر وتوفر بنادول إكسترا', 's3', '249912345678'), 'handle']);
        $this->assertStringContainsString('لسه عندك مسودة مفتوحة', $sentMessages[2]);

        // 4. Conflicting supplier warns instead of mixing items
        app()->call([new ProcessWhatsAppMessageJob('249912345678', 'فاتورة من مورد آخر مختلف', 's4', '249912345678'), 'handle']);
        $this->assertStringContainsString('عندك مسودة مفتوحة هسه لـ', $sentMessages[3]);

        // 5. Remove item #2 by 0-token command
        app()->call([new ProcessWhatsAppMessageJob('249912345678', 'احذف 2', 's5', '249912345678'), 'handle']);
        $this->assertStringContainsString('حذفت', $sentMessages[4]);
        $this->assertStringContainsString('بنادول إكسترا', $sentMessages[4]);

        // 6. Final confirm saves ONE clean draft purchase
        app()->call([new ProcessWhatsAppMessageJob('249912345678', 'تم', 's6', '249912345678'), 'handle']);
        $purchase = Purchase::with('items')->where('supplier_id', $supplier->id)->first();
        $this->assertNotNull($purchase);
        $this->assertSame(Purchase::STATUS_DRAFT, $purchase->status);
        $this->assertCount(1, $purchase->items);
        $this->assertNull(app(\App\Services\WhatsApp\WhatsAppDraftSessionService::class)->get('249912345678'));
    }

    public function test_process_whatsapp_job_uses_without_overlapping_with_safe_retry_config(): void
    {
        $job = new ProcessWhatsAppMessageJob('249912345678', 'test', 'lock_id', '249912345678');

        $this->assertSame(0, $job->tries);
        $this->assertSame(1, $job->maxExceptions);
        $middleware = $job->middleware();
        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(\Illuminate\Queue\Middleware\WithoutOverlapping::class, $middleware[0]);
    }

    public function test_create_item_draft_links_category_blocks_duplicates_and_supports_confirm_or_activate(): void
    {
        $skinCat = Category::create(['name' => 'العناية بالبشرة', 'is_active' => true]);
        $hairCat = Category::create(['name' => 'العناية بالشعر', 'is_active' => true]);
        $boxUnit = Unit::create(['name' => 'علبة كريم']);

        $sentMessages = [];
        $mockWa = $this->mock(WhatsAppResponseService::class);
        $mockWa->shouldReceive('sendTextMessage')->andReturnUsing(function ($phone, $text) use (&$sentMessages) {
            $sentMessages[] = $text;
            return true;
        });

        $mockParser = $this->mock(IntentParsingService::class);
        $mockParser->shouldReceive('parseIntent')->once()->andReturn([
            'intent'        => 'create_item_draft',
            'item_name'     => 'كريم سيرافي 340 جم',
            'category_name' => 'العناية بالبشرة',
            'unit_name'     => 'علبة كريم',
            'barcode'       => '3337875597395',
            'cost'          => 12000,
            'selling_price' => 16500,
            '_input_source' => 'image',
        ]);

        // 1. User WITHOUT item.create is blocked
        app()->call([new ProcessWhatsAppMessageJob('249912345678', 'صنف جديد', 'ci_deny', '249912345678'), 'handle']);
        $this->assertStringContainsString('لا يملك صلاحية', $sentMessages[0]);
        $this->assertDatabaseMissing('items', ['name' => 'كريم سيرافي 340 جم']);

        // 2. Grant item.create ONLY -> preview -> confirm saves INACTIVE (is_active = false)
        $this->user->givePermissionTo(['item.create']);
        $mockParser->shouldReceive('parseIntent')->once()->andReturn([
            'intent'        => 'create_item_draft',
            'item_name'     => 'كريم سيرافي 340 جم',
            'category_name' => 'العناية بالبشرة',
            'unit_name'     => 'علبة كريم',
            'barcode'       => '3337875597395',
            'cost'          => 12000,
            'selling_price' => 16500,
            '_input_source' => 'image',
        ]);

        app()->call([new ProcessWhatsAppMessageJob('249912345678', '', 'ci_1', '249912345678'), 'handle']);
        $this->assertStringContainsString('العناية بالبشرة', $sentMessages[1]);
        $this->assertStringContainsString('3337875597395', $sentMessages[1]);
        $this->assertStringNotContainsString('تأكيد وتفعيل', $sentMessages[1]);

        app()->call([new ProcessWhatsAppMessageJob('249912345678', 'تأكيد', 'ci_2', '249912345678'), 'handle']);
        $saved = Item::with(['category', 'barcodes'])->where('name', 'كريم سيرافي 340 جم')->first();
        $this->assertNotNull($saved);
        $this->assertFalse((bool) $saved->is_active);
        $this->assertSame($skinCat->id, $saved->category_id);
        $this->assertSame($boxUnit->id, $saved->base_unit_id);
        $this->assertSame('3337875597395', $saved->barcodes->first()?->barcode);

        // 3. Duplicate barcode is blocked
        $mockParser->shouldReceive('parseIntent')->once()->andReturn([
            'intent'        => 'create_item_draft',
            'item_name'     => 'منتج مختلف بنفس الباركود',
            'barcode'       => '3337875597395',
            '_input_source' => 'image',
        ]);
        app()->call([new ProcessWhatsAppMessageJob('249912345678', '', 'ci_dup', '249912345678'), 'handle']);
        $this->assertStringContainsString('مسجل مسبقاً', $sentMessages[3]);

        // 4. Manager with item.create + item.update switches category (0 tokens) and activates immediately
        $this->user->givePermissionTo(['item.update']);
        $mockParser->shouldReceive('parseIntent')->once()->andReturn([
            'intent'        => 'create_item_draft',
            'item_name'     => 'شامبو لوريال 400 مل',
            'category_name' => 'العناية بالبشرة',
            'unit_name'     => 'علبة كريم',
            'cost'          => 5000,
            'selling_price' => 7500,
            '_input_source' => 'text',
        ]);

        app()->call([new ProcessWhatsAppMessageJob('249912345678', 'صنف جديد شامبو لوريال', 'ci_act_1', '249912345678'), 'handle']);
        $this->assertStringContainsString('تأكيد وتفعيل', $sentMessages[4]);

        app()->call([new ProcessWhatsAppMessageJob('249912345678', 'تصنيف العناية بالشعر', 'ci_act_2', '249912345678'), 'handle']);
        $this->assertStringContainsString('العناية بالشعر', $sentMessages[5]);

        app()->call([new ProcessWhatsAppMessageJob('249912345678', 'تأكيد وتفعيل', 'ci_act_3', '249912345678'), 'handle']);
        $activeItem = Item::where('name', 'شامبو لوريال 400 مل')->first();
        $this->assertNotNull($activeItem);
        $this->assertTrue((bool) $activeItem->is_active);
        $this->assertSame($hairCat->id, $activeItem->category_id);
    }

    public function test_catalog_matcher_matches_arabic_spelled_english_acronyms_bidirectionally(): void
    {
        $unit = Unit::query()->create(['name' => 'حبة اختصار']);
        $cat  = Category::query()->create(['name' => 'كاميرات وإلكترونيات اختبار']);

        $bncItem = Item::create([
            'name'         => 'بى ان سى كاميرات',
            'item_type'    => 'product',
            'category_id'  => $cat->id,
            'base_unit_id' => $unit->id,
            'is_active'    => true,
        ]);

        $dvrItem = Item::create([
            'name'         => 'جهاز دي في ار 8 قناة',
            'item_type'    => 'product',
            'category_id'  => $cat->id,
            'base_unit_id' => $unit->id,
            'is_active'    => true,
        ]);

        $hdmiEng = Item::create([
            'name'         => 'HDMI Cable 5m',
            'item_type'    => 'product',
            'category_id'  => $cat->id,
            'base_unit_id' => $unit->id,
            'is_active'    => true,
        ]);

        $normalItem = Item::create([
            'name'         => 'غسول حساسه مس ناعمة',
            'item_type'    => 'product',
            'category_id'  => $cat->id,
            'base_unit_id' => $unit->id,
            'is_active'    => true,
        ]);

        $matcher = app(\App\Services\WhatsApp\WhatsAppCatalogMatcherService::class);

        // 1. "BNC كاميرات" matches "بى ان سى كاميرات" with high confidence (fuzzy = false)
        $resBnc = $matcher->findItem('BNC كاميرات');
        $this->assertSame($bncItem->id, $resBnc['match']?->id);
        $this->assertFalse($resBnc['fuzzy']);

        // 2. Voice p/b confusion: "pnc كاميرات" still matches "بى ان سى كاميرات"
        $resPnc = $matcher->findItem('pnc كاميرات');
        $this->assertSame($bncItem->id, $resPnc['match']?->id);
        $this->assertFalse($resPnc['fuzzy']);

        // 3. Acronym alone: "bnc" matches "بى ان سى كاميرات"
        $resAlone = $matcher->findItem('bnc');
        $this->assertSame($bncItem->id, $resAlone['match']?->id);

        // 4. Arabic spelled variant with ي instead of ى
        $resAr = $matcher->findItem('بي ان سي كاميرات');
        $this->assertSame($bncItem->id, $resAr['match']?->id);

        // 5. "DVR 8 قناة" matches "جهاز دي في ار 8 قناة" (with v <-> f normalization)
        $resDvr = $matcher->findItem('جهاز DVR 8 قناة');
        $this->assertSame($dvrItem->id, $resDvr['match']?->id);

        // 6. Reverse direction: Arabic spelled "اتش دي ام اي 5" matches English "HDMI Cable 5m"
        $resHdmi = $matcher->findItem('اتش دي ام اي كابل 5');
        $this->assertSame($hdmiEng->id, $resHdmi['match']?->id);

        // 7. No false positive on normal Arabic cosmetic names
        $resWrong = $matcher->findItem('bnc غسول');
        $this->assertNotSame($normalItem->id, $resWrong['match']?->id);

        // 8. Wrong noun with same acronym does not falsely match BNC cameras via single-acronym boost
        $resWrongNoun = $matcher->findItem('bnc سماعات');
        $this->assertNull($resWrongNoun['match']);

        // 9. ItemPriceInquiryHandler & ItemStockQueryHandler also resolve acronyms via smart catalog matcher
        ItemUnit::create([
            'item_id'           => $bncItem->id,
            'unit_id'           => $unit->id,
            'conversion_factor' => 1,
            'cost'              => 800,
            'price'             => 1500,
        ]);
        ItemStock::create([
            'item_id'          => $bncItem->id,
            'store_id'         => $this->store->id,
            'current_quantity' => 25,
        ]);

        $priceReply = app(\App\Services\WhatsApp\Handlers\ItemPriceInquiryHandler::class)->handle([
            'intent'    => 'rep_item_inquiry',
            'item_name' => 'pnc',
            'user'      => $this->user,
        ]);
        $this->assertStringContainsString('بى ان سى كاميرات', $priceReply);
        $this->assertStringContainsString('1,500', $priceReply);
        $this->assertStringContainsString('25', $priceReply);

        $stockReply = app(\App\Services\WhatsApp\Handlers\ItemStockQueryHandler::class)->handle([
            'intent'    => 'item_stock',
            'item_name' => 'bnc',
            'branch'    => 'all',
        ]);
        $this->assertStringContainsString('بى ان سى كاميرات', $stockReply);
        $this->assertStringContainsString('25', $stockReply);

        $notFoundReply = app(\App\Services\WhatsApp\Handlers\ItemStockQueryHandler::class)->handle([
            'intent'    => 'item_stock',
            'item_name' => 'صنف غير موجود اطلاقا',
            'branch'    => 'all',
        ]);
        $this->assertStringNotContainsString('رول اب', $notFoundReply);
        $this->assertStringNotContainsString('بنر', $notFoundReply);
    }

    public function test_small_talk_replies_humanly_without_full_menu_and_examples_once_per_day(): void
    {
        $parser = app(IntentParsingService::class);
        $parsed = $parser->parseIntent('السلام عليكم', '249912345678');
        $this->assertSame('small_talk', $parsed['intent']);
        $this->assertSame('salam', $parsed['small_talk_kind']);

        $registry = app(\App\Services\WhatsApp\QueryHandlerRegistry::class);
        $payload  = ['intent' => 'small_talk', 'small_talk_kind' => 'salam', 'user' => $this->user, 'sender_phone' => '249912345678', 'raw_message' => 'السلام عليكم'];

        $first = $registry->handle($payload);
        $this->assertStringContainsString('وعليكم السلام', $first);
        $this->assertStringContainsString('الأوامر', $first);
        $this->assertStringNotContainsString('دي الحاجات البتقدر تطلبها', $first);

        // التحية الثانية في نفس اليوم بدون أمثلة
        $second = $registry->handle($payload);
        $this->assertStringContainsString('وعليكم السلام', $second);
        $this->assertStringNotContainsString('الأوامر', $second);

        $thanks = $registry->handle(['intent' => 'small_talk', 'small_talk_kind' => 'thanks', 'user' => $this->user, 'sender_phone' => '249900000001', 'raw_message' => 'شكرا']);
        $this->assertStringContainsString('🌹', $thanks);
        $this->assertStringNotContainsString('الأوامر', $thanks);
    }

    public function test_unknown_intent_uses_safe_clarify_question_only(): void
    {
        $registry = app(\App\Services\WhatsApp\QueryHandlerRegistry::class);

        $ok = $registry->handle(['intent' => 'unknown', 'user' => $this->user, 'clarify_question' => 'تقصد *رصيد الصنف* ولا *رصيد العميل*؟']);
        $this->assertStringStartsWith('🤔 تقصد', $ok);

        // سؤال يحتوي أرقاماً (لاتينية أو هندية) يُرفض ويُستبدل بالرد الافتراضي مع الأمثلة
        foreach (['تقصد مبيعات 2025 ولا 2026؟', 'تقصد فاتورة ١٢ ولا ١٣؟'] as $q) {
            $reply = $registry->handle(['intent' => 'unknown', 'user' => $this->user, 'clarify_question' => $q]);
            $this->assertStringNotContainsString($q, $reply);
            $this->assertStringContainsString('الأوامر', $reply);
        }

        // مع وجود مسودة مفتوحة لا يُطرح سؤال توضيح (تجنباً لالتباس نعم/لا مع أوامر المسودة)
        $withDraft = $registry->handle(['intent' => 'unknown', 'user' => $this->user, '_has_open_draft' => true, 'clarify_question' => 'تقصد *المبيعات* ولا *المشتريات*؟']);
        $this->assertStringNotContainsString('🤔 تقصد', $withDraft);
    }

    public function test_draft_session_apply_edits_resolves_ordinals_before_removal(): void
    {
        $sessions = app(\App\Services\WhatsApp\WhatsAppDraftSessionService::class);
        $items    = [
            ['name' => 'بنادول', 'qty' => 10, 'unit' => 'علبة'],
            ['name' => 'أوجمنتين', 'qty' => 5, 'unit' => 'علبة'],
            ['name' => 'فولتارين', 'qty' => 3, 'unit' => 'علبة'],
            ['name' => 'سيتال', 'qty' => 1, 'unit' => 'كرتونة'],
        ];

        $res = $sessions->applyEdits($items, [
            ['action' => 'remove', 'target' => 'الأول'],
            ['action' => 'replace', 'target' => 'التالت', 'new_name' => 'فولتارين 75', 'new_qty' => 4],
            ['action' => 'update_qty', 'target' => 'الأخير', 'new_qty' => 2],
            ['action' => 'remove', 'target' => 'صنف مش موجود'],
        ]);

        $this->assertSame(['أوجمنتين', 'فولتارين 75', 'سيتال'], array_column($res['items'], 'name'));
        $this->assertEquals(4, $res['items'][1]['qty']);
        $this->assertEquals(2, $res['items'][2]['qty']);
        $this->assertSame(['صنف مش موجود'], $res['failed']);
        $this->assertContains('حذفت *بنادول*', $res['notes']);

        // الأرقام الهندية والبادئات
        $this->assertSame('3', $sessions->normalizeSelector('الصنف ٣', 4));
        $this->assertSame('2', $sessions->normalizeSelector('التاني', 4));
        $this->assertSame('4', $sessions->normalizeSelector('الأخير', 4));
    }

    public function test_quick_replace_command_and_draft_context_lists_numbered_items(): void
    {
        $sessions = app(\App\Services\WhatsApp\WhatsAppDraftSessionService::class);

        $this->assertSame(
            ['action' => 'replace', 'selector' => '3', 'new_name' => 'فولتارين 75'],
            $sessions->parseQuickSessionCommand('بدّل 3 بـ فولتارين 75')
        );
        $this->assertSame(
            ['action' => 'replace', 'selector' => 'البنادول', 'new_name' => 'بنادول اكسترا'],
            $sessions->parseQuickSessionCommand('استبدل البنادول ب بنادول اكسترا')
        );
        // "غير X لـ 5" تبقى تعديل كمية
        $this->assertSame('update_qty', $sessions->parseQuickSessionCommand('غير 2 لـ 5')['action']);

        $replaced = $sessions->replaceItem([['name' => 'بنادول', 'qty' => 10, 'unit' => 'علبة', 'alt_name' => 'panadol']], '1', 'بنادول اكسترا');
        $this->assertSame('بنادول اكسترا', $replaced['items'][0]['name']);
        $this->assertEquals(10, $replaced['items'][0]['qty']);
        $this->assertArrayNotHasKey('alt_name', $replaced['items'][0]);

        $line = $sessions->buildContextLine([
            'invoice_type' => 'sale',
            'party_name'   => 'صيدلية الأمل',
            'items'        => [['name' => 'بنادول'], ['name' => 'أوجمنتين']],
        ]);
        $this->assertStringContainsString('DRAFT_ITEMS: 1=بنادول | 2=أوجمنتين', $line);
    }

    public function test_last_query_context_is_sent_to_ai_for_follow_up_questions(): void
    {
        config()->set('services.whatsapp_ai.mode', 'gemini');
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'outputs' => [['type' => 'text', 'text' => json_encode(['intent' => 'sales_report', 'period' => 'yesterday'])]],
            ], 200),
        ]);

        $memory = app(\App\Services\WhatsApp\WhatsAppConversationMemoryService::class);
        $memory->remember('249912345678', ['intent' => 'sales_report', 'period' => 'today', 'raw_message' => 'لا يُحفظ', 'user' => $this->user]);
        $memory->remember('249912345678', ['intent' => 'create_sale_draft']); // نية غير قرائية لا تمسح السياق

        $snapshot = $memory->get('249912345678');
        $this->assertSame(['intent' => 'sales_report', 'period' => 'today'], $snapshot);
        $this->assertSame('[LAST_QUERY: intent=sales_report, period=today]', $memory->buildContextLine($snapshot));

        $parsed = app(IntentParsingService::class)->parseIntent('طيب والقبلو؟', '249912345678');
        $this->assertSame('sales_report', $parsed['intent']);

        Http::assertSent(fn ($req) => str_contains($req->url(), 'generativelanguage.googleapis.com')
            && str_contains($req->body(), 'LAST_QUERY: intent=sales_report, period=today'));
    }

    public function test_rtl_safe_prefixes_only_latin_leading_lines(): void
    {
        $fmt = app(\App\Services\WhatsApp\WhatsAppMessageFormatter::class);
        $out = explode("\n", $fmt->rtlSafe("Panadol 500 × 2\nبنادول\n*Bold* عريض\n> quote\n12 Augmentin\n"));

        $this->assertSame("\u{200F}Panadol 500 × 2", $out[0]);
        $this->assertSame('بنادول', $out[1]);
        $this->assertSame('*Bold* عريض', $out[2]);
        $this->assertSame('> quote', $out[3]);
        $this->assertSame("\u{200F}12 Augmentin", $out[4]);
        $this->assertSame('', $out[5]);
    }

    public function test_voice_items_preview_shows_default_price_and_delete_uses_preview_numbering(): void
    {
        $sentMessages = [];
        $mockWa = $this->mock(WhatsAppResponseService::class);
        $mockWa->shouldReceive('sendTextMessage')->andReturnUsing(function ($phone, $text) use (&$sentMessages) {
            $sentMessages[] = $text;
            return true;
        });

        $mockParser = $this->mock(IntentParsingService::class);
        $mockParser->shouldReceive('parseIntent')->once()->andReturn([
            'intent'                 => 'create_sale_draft',
            'customer_name'          => null,
            'payment_type'           => null,
            'items'                  => [
                ['name' => 'صنف وهمي زقزق', 'qty' => 2, 'unit' => 'علبة'],
                ['name' => 'أوجمنتين 1000', 'qty' => 3, 'unit' => 'علبة'],
            ],
            '_input_source'          => 'audio',
            '_transcript'            => 'اتنين زقزق وتلاتة أوجمنتين',
            '_requires_confirmation' => true,
        ]);

        $job1 = new ProcessWhatsAppMessageJob('249912345678', '', 'm_voice_1', '249912345678');
        app()->call([$job1, 'handle']);

        $preview = $sentMessages[0];
        $this->assertStringContainsString('الفاتورة دي لمنو', $preview);
        $this->assertStringContainsString('1,500', $preview);
        $this->assertStringContainsString('4,500', $preview);
        $this->assertStringContainsString('الإجمالي التقريبي', $preview);
        $this->assertStringContainsString('❌', $preview);
        $this->assertStringNotContainsString('اتنين زقزق وتلاتة', $preview);

        // السطر 1 في المعاينة هو الصنف غير المعروف، و"احذف 1" يجب أن تحذفه هو بالذات
        $job2 = new ProcessWhatsAppMessageJob('249912345678', 'احذف 1', 'm_voice_2', '249912345678');
        app()->call([$job2, 'handle']);

        $this->assertStringContainsString('حذفت *صنف وهمي زقزق*', $sentMessages[1]);
        $session = app(\App\Services\WhatsApp\WhatsAppDraftSessionService::class)->get('249912345678');
        $this->assertSame(['أوجمنتين 1000'], array_column($session['items'], 'name'));
        $this->assertSame(0, Sale::where('customer_id', $this->customer->id)->count());
    }
}
