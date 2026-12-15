<?php

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\Bank;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Treasury;
use App\Models\Unit;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\ApiTestCase;

class SalesRepresentativeTest extends ApiTestCase
{
    protected Store $store;
    protected Treasury $treasury;
    protected Bank $bank;
    protected Unit $unit;
    protected Item $item;
    protected ItemUnit $itemUnit;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Setting::clearRuntimeCache();

        $this->seed(FinancialStructureSeeder::class);
        $this->seed(SettingSeeder::class);

        // تجاوز فحص الترخيص في بيئة الاختبارات المعزولة
        $licenseMock = Mockery::mock(LicenseService::class);
        $licenseMock->shouldReceive('ensureActiveLicense')->andReturnNull();
        $licenseMock->shouldReceive('getStatus')->andReturn([
            'is_read_only' => false,
            'message'      => 'Active',
        ]);
        $this->app->instance(LicenseService::class, $licenseMock);

        $treasuryAccount = Account::where('code', Account::CODE_TREASURY)->firstOrFail();
        $bankAccount = Account::where('code', Account::CODE_BANKS)->firstOrFail();
        $inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();

        $this->store = Store::create([
            'name'            => 'المستودع الرئيسي للأدوية',
            'account_id'      => $inventoryAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $this->treasury = Treasury::create([
            'name'            => 'الخزينة الرئيسية',
            'account_id'      => $treasuryAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $this->bank = Bank::create([
            'name'            => 'بنك الخرطوم',
            'account_id'      => $bankAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $this->unit = Unit::create([
            'name'       => 'علبة',
            'short_name' => 'box',
            'is_active'  => true,
        ]);

        $this->item = Item::create([
            'name'          => 'أموكسيسيلين 500 مجم',
            'item_type'     => 'product',
            'profit_margin' => 25.00,
            'base_unit_id'  => $this->unit->id,
            'is_active'     => true,
        ]);

        $this->itemUnit = ItemUnit::create([
            'item_id'           => $this->item->id,
            'unit_id'           => $this->unit->id,
            'conversion_factor' => 1.0000,
            'cost'              => 50.00,
            'price'             => 100.00,
        ]);

        ItemStock::create([
            'item_id'          => $this->item->id,
            'store_id'         => $this->store->id,
            'current_quantity' => 500,
            'reorder_level'    => 10,
        ]);
    }

    public function test_feature_toggle_defaults_to_false_and_isolates_existing_sales_and_vouchers(): void
    {
        // 1. الإعداد الافتراضي معطّل تماماً في runtime
        $this->getJson('/api/settings/runtime')
            ->assertOk()
            ->assertJsonPath('data.sales_enable_representatives', false);

        // إنشاء مندوب وربطه كافتراضي لعميل، ثم التحقق أن النظام المعطّل لا يولّد له أي عمولة أو ربط في الفواتير
        $repResponse = $this->postJson('/api/sales-representatives', [
            'code'            => 'REP-001',
            'name'            => 'أحمد محمود',
            'territory'       => 'الخرطوم شرق',
            'commission_rate' => 10,
        ])->assertCreated();

        $repId = $repResponse->json('data.id');

        $customerRes = $this->postJson('/api/customers', [
            'name'                    => 'صيدلية الشفاء',
            'phone'                   => '0912345678',
            'sales_representative_id' => $repId,
        ])->assertCreated();

        $customerId = $customerRes->json('data.id');

        // 2. إنشاء فاتورة مبيعات نقدية بدون إرسال المندوب بينما النظام معطّل
        $saleRes = $this->postJson('/api/sales', [
            'invoice_type' => 'sale',
            'store_id'     => $this->store->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $customerId,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 1000,
            'grand_total'  => 1000,
            'items'        => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->itemUnit->id,
                    'quantity'     => 10,
                    'unit_price'   => 100,
                    'subtotal'     => 1000,
                    'grand_total'  => 1000,
                ],
            ],
        ])->assertCreated();

        $saleRes->assertJsonPath('data.sales_representative_id', null)
            ->assertJsonPath('data.commission_amount', 0);

        // التحقق من عدم تأثر رصيد المندوب أو توليد قيود عمولات
        $rep = SalesRepresentative::findOrFail($repId);
        $this->assertEquals(0.0, (float) $rep->current_balance);
        $this->assertEquals(0, $rep->journalLines()->count());

        // 3. إنشاء سند قبض عميل بينما النظام معطّل
        $customerAccount = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();
        $treasuryAccount = Account::where('code', Account::CODE_TREASURY)->firstOrFail();

        $voucherRes = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'receipt',
            'account_id'      => $customerAccount->id,
            'sub_ledger_type' => 'customer',
            'sub_ledger_id'   => $customerId,
            'payment_method'  => 'cash',
            'fund_account_id' => $treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 500,
            'voucher_date'    => now()->toDateString(),
        ])->assertCreated();

        $voucherRes->assertJsonPath('data.sales_representative_id', null)
            ->assertJsonPath('data.commission_amount', 0);

        $this->assertEquals(0.0, (float) $rep->fresh()->current_balance);
    }

    public function test_sales_representative_crud_opening_balance_permissions_and_delete_protection(): void
    {
        // إنشاء مندوب برصيد افتتاحي دائن (عمولات مرحلة مستحقة له)
        $createRes = $this->postJson('/api/sales-representatives', [
            'code'            => 'PH-101',
            'name'            => 'د. سارة الفاتح',
            'phone'           => '0911112222',
            'territory'       => 'أم درمان',
            'commission_rate' => 5.5,
            'opening_balance' => 250.00,
        ])->assertCreated();

        $repId = $createRes->json('data.id');
        $createRes->assertJsonPath('data.code', 'PH-101')
            ->assertJsonPath('data.territory', 'أم درمان')
            ->assertJsonPath('data.commission_rate', 5.5)
            ->assertJsonPath('data.opening_balance', 250)
            ->assertJsonPath('data.current_balance', 250);

        // التحقق من الحساب الحاكم 2105
        $repsLedger = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->firstOrFail();
        $this->assertEquals(250.0, (float) $repsLedger->current_balance);

        // تحديث المندوب وتعديل الرصيد الافتتاحي إلى سالب (مديونية عليه للشركة)
        $this->putJson("/api/sales-representatives/{$repId}", [
            'territory'       => 'بحري',
            'opening_balance' => -100.00,
        ])->assertOk()
            ->assertJsonPath('data.territory', 'بحري')
            ->assertJsonPath('data.opening_balance', -100)
            ->assertJsonPath('data.current_balance', -100);

        $this->assertEquals(-100.0, (float) $repsLedger->fresh()->current_balance);

        // فحص الصلاحيات: المراجع (Auditor) يمكنه العرض فقط ولا يمكنه الإنشاء
        Sanctum::actingAs($this->auditorUser);
        $this->getJson('/api/sales-representatives')->assertOk();
        $this->postJson('/api/sales-representatives', [
            'code' => 'PH-999',
            'name' => 'ممنوع',
        ])->assertForbidden();

        // العودة للمدير (Admin) وحذف المندوب غير المرتبط بحركات تشغيلية
        Sanctum::actingAs($this->adminUser);
        $this->deleteJson("/api/sales-representatives/{$repId}")->assertOk();
        $this->assertSoftDeleted('sales_representatives', ['id' => $repId]);
        $this->assertEquals(0.0, (float) $repsLedger->fresh()->current_balance);
    }

    public function test_full_pharma_rep_lifecycle_commissions_accounting_and_performance_report(): void
    {
        // 1. تفعيل نظام المناديب ونظام الأقساط من شاشة الإعدادات
        $this->putJson('/api/settings', [
            'settings' => [
                'sales_enable_representatives' => true,
                'sales_enable_installments'    => true,
            ],
        ])->assertOk();

        $this->getJson('/api/settings/runtime')
            ->assertOk()
            ->assertJsonPath('data.sales_enable_representatives', true);

        // 2. إنشاء مندوب بنسبة عمولة 10% وإسناده افتراضياً لصيدلية
        $repId = $this->postJson('/api/sales-representatives', [
            'code'            => 'PH-200',
            'name'            => 'د. خالد عمر',
            'territory'       => 'الخرطوم وسط',
            'commission_rate' => 10,
        ])->assertCreated()->json('data.id');

        $customerId = $this->postJson('/api/customers', [
            'name'                    => 'صيدلية النيل الحديثة',
            'phone'                   => '0999888777',
            'sales_representative_id' => $repId,
        ])->assertCreated()->json('data.id');

        // 3. فاتورة بيع مختلطة: الإجمالي 1000 (400 نقدي + 200 بنكي = 600 محصّل، و400 آجل على قسطين)
        // لم نمرر sales_representative_id للتأكد من الوراثة التلقائية من العميل
        $saleRes = $this->postJson('/api/sales', [
            'invoice_type' => 'sale',
            'store_id'     => $this->store->id,
            'treasury_id'  => $this->treasury->id,
            'bank_id'      => $this->bank->id,
            'customer_id'  => $customerId,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'credit',
            'cash_amount'  => 400,
            'bank_amount'  => 200,
            'subtotal'     => 1000,
            'grand_total'  => 1000,
            'installments' => [
                ['due_date' => now()->addDays(7)->toDateString(), 'amount' => 100, 'label' => 'الدفعة 1'],
                ['due_date' => now()->addDays(14)->toDateString(), 'amount' => 300, 'label' => 'الدفعة 2'],
            ],
            'items' => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->itemUnit->id,
                    'quantity'     => 10,
                    'unit_price'   => 100,
                    'subtotal'     => 1000,
                    'grand_total'  => 1000,
                ],
            ],
        ])->assertCreated();

        $saleId = $saleRes->json('data.id');

        // العمولة المتوقعة = 10% × 600 = 60.00 (الآجل 400 لا يُحتسب عليه عمولة حتى يُحصّل)
        $saleRes->assertJsonPath('data.sales_representative_id', $repId)
            ->assertJsonPath('data.commission_rate', 10)
            ->assertJsonPath('data.commission_amount', 60);

        // التحقق من توازن القيد المحاسبي ورصيد المندوب وحساب المصروف 4105
        $sale = Sale::findOrFail($saleId);
        $entry = JournalEntry::with('lines')->findOrFail($sale->journal_entry_id);
        $this->assertEquals(
            round((float) $entry->lines->sum('debit'), 2),
            round((float) $entry->lines->sum('credit'), 2)
        );
        $this->assertEquals(60.0, (float) SalesRepresentative::findOrFail($repId)->current_balance);
        $this->assertEquals(60.0, (float) Account::where('code', Account::CODE_SALES_REP_COMMISSIONS)->value('current_balance'));

        // حماية المندوب من الحذف لوجود فواتير مرتبطة به
        $this->deleteJson("/api/sales-representatives/{$repId}")->assertStatus(422);

        // 4. مرتجع نقدي بمبلغ 100 من نفس الفاتورة (يرث المندوب والنسبة ويعكس عمولة 10.00)
        $cashReturnRes = $this->postJson('/api/sales', [
            'invoice_type' => 'return',
            'parent_id'    => $saleId,
            'store_id'     => $this->store->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $customerId,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 100,
            'grand_total'  => 100,
            'items'        => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->itemUnit->id,
                    'quantity'     => 1,
                    'unit_price'   => 100,
                    'subtotal'     => 100,
                    'grand_total'  => 100,
                ],
            ],
        ])->assertCreated();

        $cashReturnRes->assertJsonPath('data.sales_representative_id', $repId)
            ->assertJsonPath('data.commission_amount', 10);

        // الرصيد الآن = 60 - 10 = 50
        $this->assertEquals(50.0, (float) SalesRepresentative::findOrFail($repId)->current_balance);

        // 5. مرتجع آجل بمبلغ 100 (لا يعكس عمولة تحصيل لأن المبلغ لم يُحصّل نقداً)
        $this->postJson('/api/sales', [
            'invoice_type' => 'return',
            'parent_id'    => $saleId,
            'store_id'     => $this->store->id,
            'customer_id'  => $customerId,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'credit',
            'subtotal'     => 100,
            'grand_total'  => 100,
            'items'        => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->itemUnit->id,
                    'quantity'     => 1,
                    'unit_price'   => 100,
                    'subtotal'     => 100,
                    'grand_total'  => 100,
                ],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.commission_amount', 0);

        $this->assertEquals(50.0, (float) SalesRepresentative::findOrFail($repId)->current_balance);

        // 6. تحصيل القسط الأول (100 نقدي) -> يورث المندوب من الفاتورة ويضيف عمولة 10.00
        $firstInstallment = SaleInstallment::where('sale_id', $saleId)->orderBy('installment_number')->firstOrFail();

        $collectRes = $this->postJson("/api/installments/{$firstInstallment->id}/collect", [
            'payment_method' => 'cash',
            'treasury_id'    => $this->treasury->id,
            'amount'         => 100,
            'payment_date'   => now()->toDateString(),
        ])->assertCreated();

        $collectRes->assertJsonPath('data.voucher.sales_representative_id', $repId)
            ->assertJsonPath('data.voucher.commission_amount', 10);

        // الرصيد الآن = 50 + 10 = 60
        $this->assertEquals(60.0, (float) SalesRepresentative::findOrFail($repId)->current_balance);

        // 7. سند قبض مباشر من العميل بمبلغ 200 -> يضيف عمولة 20.00 (الرصيد = 80)
        $customerAccount = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();
        $treasuryAccount = Account::where('code', Account::CODE_TREASURY)->firstOrFail();

        $this->postJson('/api/vouchers', [
            'voucher_type'    => 'receipt',
            'account_id'      => $customerAccount->id,
            'sub_ledger_type' => 'customer',
            'sub_ledger_id'   => $customerId,
            'payment_method'  => 'cash',
            'fund_account_id' => $treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 200,
            'voucher_date'    => now()->toDateString(),
        ])->assertCreated()
            ->assertJsonPath('data.sales_representative_id', $repId)
            ->assertJsonPath('data.commission_amount', 20);

        $this->assertEquals(80.0, (float) SalesRepresentative::findOrFail($repId)->current_balance);

        // 8. سند صرف للمندوب بمبلغ 120 (تصفية عمولة 80 + سلفة/مديونية 40 -> رصيده يصبح -40)
        $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'sub_ledger_type' => 'sales_representative',
            'sub_ledger_id'   => $repId,
            'payment_method'  => 'cash',
            'fund_account_id' => $treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 120,
            'voucher_date'    => now()->toDateString(),
            'notes'           => 'صرف عمولات وسلفة مندوب',
        ])->assertCreated()
            ->assertJsonPath('data.sub_ledger_type', 'sales_representative')
            ->assertJsonPath('data.commission_amount', 0);

        $this->assertEquals(-40.0, (float) SalesRepresentative::findOrFail($repId)->current_balance);

        // 9. كشف الحساب المساعد (Sub-Ledger Statement) للمندوب يطابق الرصيد -40.00 بدقة
        $statementRes = $this->getJson('/api/reports/financial/sub-ledger?' . http_build_query([
            'sub_ledger_type' => 'sales_representative',
            'sub_ledger_id'   => $repId,
        ]))->assertOk();

        $this->assertEquals(-40.0, (float) $statementRes->json('grandSummary.closing_balance'));

        // 10. تقرير أداء المناديب في SalesReportController
        $reportRes = $this->getJson('/api/reports/sales/representatives-performance?' . http_build_query([
            'sales_representative_id' => $repId,
        ]))->assertOk();

        $reportRes->assertJsonPath('data.0.sales_invoices_count', 1)
            ->assertJsonPath('data.0.returns_invoices_count', 2)
            ->assertJsonPath('data.0.receipt_vouchers_count', 2)
            ->assertJsonPath('data.0.sales_total', 1000)
            ->assertJsonPath('data.0.returns_total', 200)
            ->assertJsonPath('data.0.net_sales', 800)
            ->assertJsonPath('data.0.invoice_collections', 600)
            ->assertJsonPath('data.0.vouchers_collections', 300)
            ->assertJsonPath('data.0.cash_returns_total', 100)
            ->assertJsonPath('data.0.net_collections', 800)
            ->assertJsonPath('data.0.earned_commission', 80)
            ->assertJsonPath('data.0.paid_out_amount', 120)
            ->assertJsonPath('data.0.current_balance', -40);
    }

    public function test_financial_structure_seeder_preserves_existing_account_balances_on_rerun(): void
    {
        $treasuryAccount = Account::where('code', Account::CODE_TREASURY)->firstOrFail();
        $repsLedger = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->firstOrFail();

        $treasuryAccount->update([
            'name'            => 'خزينة مخصصة للعميل',
            'opening_balance' => 15000.00,
            'current_balance' => 27500.50,
        ]);

        $repsLedger->update([
            'opening_balance' => 500.00,
            'current_balance' => 1250.75,
        ]);

        // إعادة تشغيل السـيدر على قاعدة بيانات فيها أرصدة قائمة
        $this->seed(FinancialStructureSeeder::class);

        $treasuryAccount->refresh();
        $repsLedger->refresh();

        $this->assertEquals('خزينة مخصصة للعميل', $treasuryAccount->name);
        $this->assertEquals(15000.00, (float) $treasuryAccount->opening_balance);
        $this->assertEquals(27500.50, (float) $treasuryAccount->current_balance);

        $this->assertEquals(500.00, (float) $repsLedger->opening_balance);
        $this->assertEquals(1250.75, (float) $repsLedger->current_balance);
    }
}
