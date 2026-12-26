<?php

namespace Tests\Feature;

use App\Jobs\ProcessWhatsAppMessageJob;
use App\Models\Account;
use App\Models\Bank;
use App\Models\Category;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemMovement;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Treasury;
use App\Models\Unit;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\LicenseService;
use App\Services\SaleService;
use App\Services\WhatsApp\Handlers\HelpQueryHandler;
use App\Services\WhatsApp\Handlers\ItemPriceInquiryHandler;
use App\Services\WhatsApp\Handlers\SaleDraftWhatsAppHandler;
use App\Services\WhatsApp\Handlers\SalesQueryHandler;
use App\Services\WhatsApp\IntentParsingService;
use App\Services\WhatsApp\WhatsAppResponseService;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SaleDraftAndWhatsAppRoleTest extends TestCase
{
    use DatabaseTransactions;

    protected Store $store;
    protected Treasury $treasury;
    protected Bank $bank;
    protected Customer $customer;
    protected Item $item;
    protected ItemUnit $itemUnit;
    protected ?CostCenter $costCenter = null;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $licenseMock = $this->mock(LicenseService::class);
        $licenseMock->shouldReceive('getStatus')->andReturn([
            'is_read_only' => false,
            'message'      => 'Active',
        ]);
        $licenseMock->shouldReceive('ensureActiveLicense')->andReturnNull();

        // ضمان وجود الصلاحيات الأساسية والمحاسبية في بيئة الاختبار
        foreach ([
            'user.view', 'user.create', 'user.update',
            'sale.view', 'sale.create', 'sale.update', 'sale.delete', 'sale.draft', 'sale.confirm',
            'item.view', 'customer.view', 'report.financial', 'report.item_sales', 'dashboard.manager',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'api']);
        }

        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'api']);

        // ضمان وجود الحسابات السيادية
        $accounts = [
            Account::CODE_TREASURY              => ['name' => 'الخزائن', 'type' => 'cash', 'nature' => 'debit'],
            Account::CODE_BANKS                 => ['name' => 'البنوك', 'type' => 'bank', 'nature' => 'debit'],
            Account::CODE_CUSTOMERS             => ['name' => 'العملاء', 'type' => 'customer', 'nature' => 'debit'],
            Account::CODE_INCOME                => ['name' => 'إيرادات المبيعات', 'type' => 'income', 'nature' => 'credit'],
            Account::CODE_INVENTORY             => ['name' => 'المخزون', 'type' => 'system', 'nature' => 'debit'],
            Account::CODE_COGS                  => ['name' => 'تكلفة البضاعة المباعة', 'type' => 'expense', 'nature' => 'debit'],
            Account::CODE_SALES_REPS_LEDGER     => ['name' => 'ذمم المناديب', 'type' => 'system', 'nature' => 'credit'],
            Account::CODE_SALES_REP_COMMISSIONS => ['name' => 'عمولات المناديب', 'type' => 'expense', 'nature' => 'debit'],
        ];

        foreach ($accounts as $code => $meta) {
            Account::firstOrCreate(
                ['code' => $code],
                array_merge($meta, ['opening_balance' => 0, 'current_balance' => 0])
            );
        }

        // تعطيل الميزات الاختيارية أثناء الاختبار القياسي وتفعيلها عند الحاجة
        Setting::updateOrCreate(['key' => 'inventory_enable_batches'], ['value' => '0']);
        Setting::updateOrCreate(['key' => 'sales_enable_installments'], ['value' => '0']);
        Setting::updateOrCreate(['key' => 'sales_enable_representatives'], ['value' => '1']);

        $this->store = Store::query()->create([
            'name'            => 'مخزن اختبار رئيسي',
            'location'        => 'الخرطوم',
            'account_id'      => Account::where('code', Account::CODE_INVENTORY)->value('id'),
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $this->treasury = Treasury::query()->create([
            'name'            => 'خزينة اختبار',
            'account_id'      => Account::where('code', Account::CODE_TREASURY)->value('id'),
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => true,
        ]);

        $this->bank = Bank::query()->create([
            'name'            => 'بنك اختبار',
            'account_id'      => Account::where('code', Account::CODE_BANKS)->value('id'),
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => true,
        ]);

        $this->customer = Customer::query()->create([
            'name'            => 'صيدلية الأمل التجريبية',
            'phone'           => '249911112222',
            'credit_limit'    => 10000,
            'account_id'      => Account::where('code', Account::CODE_CUSTOMERS)->value('id'),
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $category = Category::query()->create(['name' => 'أدوية اختبار']);
        $unit = Unit::query()->create(['name' => 'علبة']);

        $this->item = Item::query()->create([
            'name'         => 'بنادول إكسترا 500',
            'category_id'  => $category->id,
            'base_unit_id' => $unit->id,
            'item_type'    => 'product',
            'is_active'    => true,
        ]);

        $this->itemUnit = ItemUnit::query()->create([
            'item_id'           => $this->item->id,
            'unit_id'           => $unit->id,
            'conversion_factor' => 1,
            'cost'              => 1200,
            'price'             => 2000,
        ]);

        ItemStock::query()->create([
            'item_id'          => $this->item->id,
            'store_id'         => $this->store->id,
            'current_quantity' => 50,
            'reorder_level'    => 5,
        ]);

        if (CostCenter::hasActiveLeafCenters()) {
            $this->costCenter = CostCenter::query()
                ->where('is_active', true)
                ->get()
                ->first(fn (CostCenter $c) => !$c->hasChildren());
        }
    }

    protected function makeUserWithPermissions(array $permissions, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'store_id'       => $this->store->id,
            'treasury_id'    => $this->treasury->id,
            'bank_id'        => $this->bank->id,
            'cost_center_id' => $this->costCenter?->id,
        ], $attributes));

        if (!empty($permissions)) {
            $user->givePermissionTo($permissions);
        }

        return $user->fresh();
    }

    protected function salePayload(array $overrides = []): array
    {
        return array_merge([
            'invoice_type'    => 'sale',
            'store_id'        => $this->store->id,
            'cost_center_id'  => $this->costCenter?->id,
            'treasury_id'     => $this->treasury->id,
            'customer_id'     => $this->customer->id,
            'invoice_date'    => now()->format('Y-m-d H:i:s'),
            'payment_type'    => 'credit',
            'subtotal'        => 4000,
            'discount_amount' => 0,
            'tax_amount'      => 0,
            'grand_total'     => 4000,
            'items'           => [
                [
                    'item_id'         => $this->item->id,
                    'item_unit_id'    => $this->itemUnit->id,
                    'quantity'        => 2,
                    'unit_price'      => 2000,
                    'subtotal'        => 4000,
                    'discount_amount' => 0,
                    'grand_total'     => 4000,
                ],
            ],
        ], $overrides);
    }

    public function test_user_phone_normalization_uniqueness_and_sales_rep_binding_via_api(): void
    {
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('Super Admin');
        Sanctum::actingAs($superAdmin);

        $rep = SalesRepresentative::query()->create([
            'code'            => 'REP-TEST-901',
            'name'            => 'مندوب اختبار ميداني',
            'phone'           => '249922001122',
            'commission_rate' => 5.0,
            'account_id'      => Account::where('code', Account::CODE_SALES_REPS_LEDGER)->value('id'),
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => true,
        ]);

        $response = $this->postJson('/api/users', [
            'full_name'               => 'أحمد المندوب',
            'username'                => 'rep_ahmed_test',
            'email'                   => 'rep.ahmed@example.com',
            'phone'                   => '+249 92-200-1122',
            'password'                => 'secret123',
            'password_confirmation'   => 'secret123',
            'type'                    => 'regular',
            'sales_representative_id' => $rep->id,
            'roles'                   => ['Admin'],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.phone', '249922001122')
            ->assertJsonPath('data.sales_representative_id', $rep->id)
            ->assertJsonPath('data.sales_representative.name', 'مندوب اختبار ميداني');

        // منع تكرار نفس رقم الهاتف حتى مع اختلاف التنسيق
        $this->postJson('/api/users', [
            'full_name'             => 'مستخدم مكرر',
            'username'              => 'dup_rep_test',
            'email'                 => 'dup.rep@example.com',
            'phone'                 => '00249922001122',
            'password'              => 'secret123',
            'password_confirmation' => 'secret123',
            'type'                  => 'regular',
            'roles'                 => ['Admin'],
        ])->assertStatus(422)
          ->assertJsonValidationErrors(['phone']);
    }

    public function test_legacy_cashier_with_sale_create_creates_confirmed_sale_without_status_field(): void
    {
        $cashier = $this->makeUserWithPermissions(['sale.view', 'sale.create']);
        Sanctum::actingAs($cashier);

        $response = $this->postJson('/api/sales', $this->salePayload());

        $response->assertCreated()
            ->assertJsonPath('data.status', Sale::STATUS_CONFIRMED)
            ->assertJsonPath('data.source', Sale::SOURCE_WEB);

        $saleId = $response->json('data.id');
        $sale = Sale::findOrFail($saleId);

        $this->assertTrue($sale->isConfirmed());
        $this->assertNotNull($sale->journal_entry_id);
        $this->assertEquals(48.0, (float) ItemStock::where('item_id', $this->item->id)->where('store_id', $this->store->id)->value('current_quantity'));
        $this->assertEquals(4000.0, (float) $this->customer->fresh()->current_balance);
    }

    public function test_sales_rep_with_only_sale_draft_creates_draft_with_zero_effects_and_cannot_confirm(): void
    {
        $repUser = $this->makeUserWithPermissions(['sale.view', 'sale.draft']);
        Sanctum::actingAs($repUser);

        // محاولة إنشاء فاتورة مؤكدة مباشرة يجب أن تُرفض بـ 403
        $this->postJson('/api/sales', $this->salePayload(['status' => Sale::STATUS_CONFIRMED]))
            ->assertForbidden();

        // إنشاء مسودة بنجاح دون خصم مخزون ودون قيد محاسبي ودون تغيير رصيد العميل
        $draftResp = $this->postJson('/api/sales', $this->salePayload([
            'status'      => Sale::STATUS_DRAFT,
            'treasury_id' => null,
            'payment_type' => 'cash',
        ]));

        $draftResp->assertCreated()
            ->assertJsonPath('data.status', Sale::STATUS_DRAFT)
            ->assertJsonPath('data.status_lbl', 'مسودة')
            ->assertJsonPath('data.confirmed_by', null);

        $sale = Sale::findOrFail($draftResp->json('data.id'));

        $this->assertTrue($sale->isDraft());
        $this->assertNull($sale->journal_entry_id);
        $this->assertEquals(0, ItemMovement::where('document_no', $sale->invoice_number)->count());
        $this->assertEquals(50.0, (float) ItemStock::where('item_id', $this->item->id)->where('store_id', $this->store->id)->value('current_quantity'));
        $this->assertEquals(0.0, (float) $this->customer->fresh()->current_balance);

        // المندوب لا يستطيع اعتماد المسودة
        $this->postJson("/api/sales/{$sale->id}/confirm")
            ->assertForbidden();

        // ولا يستطيع ترقيتها عبر update بدون صلاحية sale.confirm
        $this->putJson("/api/sales/{$sale->id}", $this->salePayload([
            'status' => Sale::STATUS_CONFIRMED,
        ]))->assertForbidden();
    }

    public function test_draft_sale_is_isolated_from_dashboard_reports_daily_summary_and_whatsapp_queries(): void
    {
        $accountant = $this->makeUserWithPermissions([
            'sale.view', 'sale.draft', 'sale.confirm', 'report.financial', 'report.item_sales', 'dashboard.manager',
        ]);
        Sanctum::actingAs($accountant);

        $beforeDashboard = app(DashboardService::class)->getManagerStats([
            'from_date' => now()->toDateString(),
            'to_date'   => now()->toDateString(),
        ]);

        // إنشاء مسودة بقيمة 6000
        $draft = app(SaleService::class)->createSale($this->salePayload([
            'status'      => Sale::STATUS_DRAFT,
            'subtotal'    => 6000,
            'grand_total' => 6000,
            'items'       => [
                [
                    'item_id'         => $this->item->id,
                    'item_unit_id'    => $this->itemUnit->id,
                    'quantity'        => 3,
                    'unit_price'      => 2000,
                    'subtotal'        => 6000,
                    'discount_amount' => 0,
                    'grand_total'     => 6000,
                ],
            ],
        ]), $accountant->id);

        // 1. DashboardService يجب ألا تتأثر بالمسودة
        $afterDraftDashboard = app(DashboardService::class)->getManagerStats([
            'from_date' => now()->toDateString(),
            'to_date'   => now()->toDateString(),
        ]);
        $this->assertEquals($beforeDashboard['net_sales_amount'], $afterDraftDashboard['net_sales_amount']);
        $this->assertEquals(
            $beforeDashboard['operational_volume']['total_sales_invoices'],
            $afterDraftDashboard['operational_volume']['total_sales_invoices']
        );

        // 2. ملخص الكاشير اليومي يجب ألا يحسب المسودة
        $dailySummary = app(SaleService::class)->getUserDailySummary($accountant->id, now()->toDateString());
        $this->assertEquals(0, $dailySummary['sales_count']);
        $this->assertEquals(0.0, $dailySummary['sales_total']);

        // 3. تقرير مبيعات الأصناف يجب ألا يظهر الصنف من المسودة
        $this->getJson('/api/reports/sales/items-summary?item_id=' . $this->item->id)
            ->assertOk()
            ->assertJsonPath('summary.total_sales_amount', 0);

        // 4. استعلام مبيعات الواتساب يجب ألا يحسب المسودة
        $waBeforeConfirm = app(SalesQueryHandler::class)->handle([
            'intent' => 'sales_report',
            'period' => 'today',
            'branch' => 'all',
        ]);
        $this->assertStringNotContainsString('6,000', $waBeforeConfirm);

        // 5. الآن نعتمد المسودة عبر POST /api/sales/{sale}/confirm
        $confirmResp = $this->postJson("/api/sales/{$draft->id}/confirm");
        $confirmResp->assertOk()
            ->assertJsonPath('data.status', Sale::STATUS_CONFIRMED)
            ->assertJsonPath('data.confirmed_by', $accountant->id);

        $confirmed = $draft->fresh();
        $this->assertTrue($confirmed->isConfirmed());
        $this->assertNotNull($confirmed->journal_entry_id);
        $this->assertEquals(47.0, (float) ItemStock::where('item_id', $this->item->id)->where('store_id', $this->store->id)->value('current_quantity'));
        $this->assertEquals(6000.0, (float) $this->customer->fresh()->current_balance);

        // بعد الاعتماد تظهر فوراً في لوحة التحكم وتقرير الأصناف وملخص اليوم
        $afterConfirmDashboard = app(DashboardService::class)->getManagerStats([
            'from_date' => now()->toDateString(),
            'to_date'   => now()->toDateString(),
        ]);
        $this->assertEquals(
            round($beforeDashboard['net_sales_amount'] + 6000, 2),
            $afterConfirmDashboard['net_sales_amount']
        );

        $dailyAfter = app(SaleService::class)->getUserDailySummary($accountant->id, now()->toDateString());
        $this->assertEquals(1, $dailyAfter['sales_count']);
        $this->assertEquals(6000.0, $dailyAfter['sales_total']);

        $this->getJson('/api/reports/sales/items-summary?item_id=' . $this->item->id)
            ->assertOk()
            ->assertJsonPath('summary.total_sales_amount', 6000);
    }

    public function test_draft_sale_can_be_updated_and_deleted_cleanly_while_confirmed_cannot_revert_to_draft(): void
    {
        $manager = $this->makeUserWithPermissions(['sale.view', 'sale.draft', 'sale.confirm', 'sale.update', 'sale.delete']);
        Sanctum::actingAs($manager);

        $draft = app(SaleService::class)->createSale($this->salePayload([
            'status' => Sale::STATUS_DRAFT,
        ]), $manager->id);

        // تعديل المسودة بنجاح
        $this->putJson("/api/sales/{$draft->id}", $this->salePayload([
            'status'      => Sale::STATUS_DRAFT,
            'subtotal'    => 6000,
            'grand_total' => 6000,
            'items'       => [
                [
                    'item_id'         => $this->item->id,
                    'item_unit_id'    => $this->itemUnit->id,
                    'quantity'        => 3,
                    'unit_price'      => 2000,
                    'subtotal'        => 6000,
                    'discount_amount' => 0,
                    'grand_total'     => 6000,
                ],
            ],
        ]))->assertOk()
          ->assertJsonPath('data.status', Sale::STATUS_DRAFT)
          ->assertJsonPath('data.grand_total', 6000);

        $this->assertEquals(50.0, (float) ItemStock::where('item_id', $this->item->id)->where('store_id', $this->store->id)->value('current_quantity'));

        // حذف المسودة بسلاسة
        $this->deleteJson("/api/sales/{$draft->id}")->assertOk();
        $this->assertSoftDeleted('sales', ['id' => $draft->id]);

        // فاتورة مؤكدة لا يمكن إعادتها لمسودة
        $confirmed = app(SaleService::class)->createSale($this->salePayload([
            'status' => Sale::STATUS_CONFIRMED,
        ]), $manager->id);

        $this->putJson("/api/sales/{$confirmed->id}", $this->salePayload([
            'status' => Sale::STATUS_DRAFT,
        ]))->assertStatus(422)
          ->assertJsonValidationErrors(['status']);
    }

    public function test_whatsapp_spatie_authorization_blocks_unauthorized_intents_and_filters_help_menu(): void
    {
        $repUser = $this->makeUserWithPermissions(['item.view', 'sale.draft'], [
            'full_name' => 'مندوب مبيعات مقيد',
            'phone'     => '249955443322',
        ]);

        $superAdmin = User::factory()->create([
            'full_name' => 'المدير العام',
            'phone'     => '249966554433',
        ]);
        $superAdmin->assignRole('Super Admin');

        $resolver = app(WhatsAppUserResolverService::class);

        // المندوب مسموح له بالاستعلام عن الصنف وإنشاء المسودة، وممنوع من السيولة والمبيعات
        $this->assertTrue($resolver->authorizeIntent('249955443322', 'rep_item_inquiry')['allowed']);
        $this->assertTrue($resolver->authorizeIntent('249955443322', 'create_sale_draft')['allowed']);
        $this->assertFalse($resolver->authorizeIntent('249955443322', 'liquidity_summary')['allowed']);
        $this->assertFalse($resolver->authorizeIntent('249955443322', 'sales_report')['allowed']);

        // Super Admin مسموح له بكل شيء عبر Gate::before
        $this->assertTrue($resolver->authorizeIntent('249966554433', 'liquidity_summary')['allowed']);
        $this->assertTrue($resolver->authorizeIntent('249966554433', 'create_sale_draft')['allowed']);

        // قائمة التعليمات تُفلتر ديناميكياً حسب الصلاحيات
        $repHelp = app(HelpQueryHandler::class)->handle(['intent' => 'help_menu', 'user' => $repUser]);
        $this->assertStringContainsString('إنشاء مسودة فاتورة', $repHelp);
        $this->assertStringNotContainsString('السيولة', $repHelp);

        $adminHelp = app(HelpQueryHandler::class)->handle(['intent' => 'help_menu', 'user' => $superAdmin]);
        $this->assertStringContainsString('السيولة', $adminHelp);
        $this->assertStringContainsString('إنشاء مسودة فاتورة', $adminHelp);

        // فحص التكامل الكامل في ProcessWhatsAppMessageJob عند محاولة المندوب طلب السيولة
        $parserMock = $this->mock(IntentParsingService::class);
        $parserMock->shouldReceive('parseIntent')->once()->andReturn([
            'intent' => 'liquidity_summary',
            'branch' => 'all',
        ]);

        $sentMessages = [];
        $responseMock = $this->mock(WhatsAppResponseService::class);
        $responseMock->shouldReceive('sendTextMessage')->once()->andReturnUsing(function ($phone, $msg) use (&$sentMessages) {
            $sentMessages[] = $msg;
            return true;
        });

        $job = new ProcessWhatsAppMessageJob('249955443322', 'السيولة', 'msg-test-001');
        $job->handle(
            $parserMock,
            app(\App\Services\WhatsApp\ReportManagerService::class),
            $responseMock,
            $resolver
        );

        $this->assertCount(1, $sentMessages);
        $this->assertStringContainsString('لا يملك صلاحية', $sentMessages[0]);
    }

    public function test_whatsapp_backward_compatibility_when_no_user_phones_configured(): void
    {
        // تفريغ أرقام الهواتف في المعاملة الحالية لمحاكاة عميل قديم لم يضف أرقام للمستخدمين بعد
        User::query()->update(['phone' => null]);

        $resolver = app(WhatsAppUserResolverService::class);

        $this->assertFalse($resolver->hasAnyConfiguredPhones());
        $this->assertTrue($resolver->authorizeIntent('249999888777', 'sales_report')['allowed']);
        $this->assertFalse($resolver->authorizeIntent('249999888777', 'create_sale_draft')['allowed']);
    }

    public function test_whatsapp_rep_item_inquiry_returns_selling_price_availability_and_expiry_without_cost(): void
    {
        Setting::updateOrCreate(['key' => 'inventory_enable_batches'], ['value' => '1']);
        $this->item->update(['track_batches' => true]);

        ItemBatch::query()->create([
            'item_id'          => $this->item->id,
            'store_id'         => $this->store->id,
            'batch_number'     => 'BN-2027-A',
            'expiry_date'      => now()->addMonths(8)->toDateString(),
            'current_quantity' => 50,
            'unit_cost'        => 1200,
            'is_active'        => true,
        ]);

        $repUser = $this->makeUserWithPermissions(['item.view']);

        $reply = app(ItemPriceInquiryHandler::class)->handle([
            'intent'    => 'rep_item_inquiry',
            'item_name' => 'بنادول',
            'user'      => $repUser,
        ]);

        $this->assertStringContainsString('بنادول إكسترا 500', $reply);
        $this->assertStringContainsString('2,000', $reply);
        $this->assertStringContainsString('50', $reply);
        $this->assertStringContainsString('BN-2027-A', $reply);
        // ممنوع نهائياً تسريب سعر التكلفة (1200)
        $this->assertStringNotContainsString('1,200', $reply);
        $this->assertStringNotContainsString('1200', $reply);
    }

    public function test_whatsapp_create_sale_draft_saves_draft_with_warnings_and_zero_stock_or_journal_impact(): void
    {
        $repUser = $this->makeUserWithPermissions(['sale.draft', 'item.view'], [
            'full_name' => 'المندوب خالد',
            'phone'     => '249977665544',
        ]);

        $journalsBefore = JournalEntry::count();

        $reply = app(SaleDraftWhatsAppHandler::class)->handle([
            'intent'        => 'create_sale_draft',
            'customer_name' => 'صيدلية الأمل',
            'payment_type'  => 'credit',
            'items'         => [
                ['name' => 'بنادول إكسترا', 'qty' => 6, 'unit' => 'علبة'],
                ['name' => 'صنف غير موجود بالمرة', 'qty' => 2, 'unit' => null],
            ],
            'user' => $repUser,
        ]);

        $this->assertStringContainsString('تم إنشاء مسودة فاتورة مبيعات بنجاح', $reply);
        $this->assertStringContainsString('صيدلية الأمل التجريبية', $reply);
        $this->assertStringContainsString('12,000', $reply);
        $this->assertStringContainsString('صنف غير موجود بالمرة', $reply);
        // تنبيه تجاوز حد الائتمان (12000 > 10000)
        $this->assertStringContainsString('تنبيه ائتمان', $reply);

        $draft = Sale::where('source', Sale::SOURCE_WHATSAPP)
            ->where('user_id', $repUser->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($draft);
        $this->assertEquals(Sale::STATUS_DRAFT, $draft->status);
        $this->assertEquals(Sale::SOURCE_WHATSAPP, $draft->source);
        $this->assertNull($draft->journal_entry_id);
        $this->assertEquals(12000.0, (float) $draft->grand_total);
        $this->assertEquals($journalsBefore, JournalEntry::count());
        $this->assertEquals(50.0, (float) ItemStock::where('item_id', $this->item->id)->where('store_id', $this->store->id)->value('current_quantity'));
        $this->assertEquals(0.0, (float) $this->customer->fresh()->current_balance);
    }
}
