<?php

namespace Tests\Feature\Api;

use App\Models\Account;
use App\Models\Bank;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\Sale;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Treasury;
use App\Models\Unit;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\ApiTestCase;

class SalesRepresentativeDualCommissionTest extends ApiTestCase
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
            'name'            => 'المستودع الرئيسي',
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
            'name'          => 'باراسيتامول 500 مجم',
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

    protected function enableRepresentatives(): void
    {
        $this->putJson('/api/settings', [
            'settings' => [
                'sales_enable_representatives' => true,
            ],
        ])->assertOk();
    }

    public function test_disabled_feature_completely_isolates_sales_commission_and_collector(): void
    {
        $rep = $this->postJson('/api/sales-representatives', [
            'name'                  => 'مندوب معزول',
            'sales_commission_rate' => 3.0,
            'commission_rate'       => 5.0,
        ])->assertCreated()->json('data');

        $customerId = $this->postJson('/api/customers', [
            'name'                    => 'عميل قديم',
            'sales_representative_id' => $rep['id'],
        ])->assertCreated()->json('data.id');

        $saleRes = $this->postJson('/api/sales', [
            'invoice_type' => 'sale',
            'store_id'     => $this->store->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $customerId,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 1000,
            'grand_total'  => 1000,
            'items'        => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 10,
                'unit_price'   => 100,
                'subtotal'     => 1000,
                'grand_total'  => 1000,
            ]],
        ])->assertCreated();

        $saleRes->assertJsonPath('data.sales_representative_id', null)
            ->assertJsonPath('data.sales_commission_amount', 0)
            ->assertJsonPath('data.collection_representative_id', null)
            ->assertJsonPath('data.commission_amount', 0)
            ->assertJsonPath('data.total_commission_amount', 0);

        $this->assertEquals(0.0, (float) SalesRepresentative::findOrFail($rep['id'])->current_balance);
    }

    public function test_split_sales_and_collection_commissions_across_different_reps_and_returns(): void
    {
        $this->enableRepresentatives();

        // المندوب (أ): عمولة بيع 1%، عمولة تحصيل 2%
        $repA = $this->postJson('/api/sales-representatives', [
            'name'                  => 'المندوب أ',
            'sales_commission_rate' => 1.0,
            'commission_rate'       => 2.0,
        ])->assertCreated()->json('data');

        // المندوب (ب): عمولة بيع 1%، عمولة تحصيل 2.5%
        $repB = $this->postJson('/api/sales-representatives', [
            'name'                  => 'المندوب ب',
            'sales_commission_rate' => 1.0,
            'commission_rate'       => 2.5,
        ])->assertCreated()->json('data');

        $this->assertEquals(1.0, (float) $repA['sales_commission_rate']);
        $this->assertEquals(2.0, (float) $repA['commission_rate']);

        $customerRes = $this->postJson('/api/customers', [
            'name'                    => 'صيدلية النور',
            'sales_representative_id' => $repA['id'],
        ])->assertCreated();

        $customerRes->assertJsonPath('data.sales_representative.sales_commission_rate', 1)
            ->assertJsonPath('data.sales_representative.commission_rate', 2);
        $customerId = $customerRes->json('data.id');

        // 1. فاتورة آجلة بـ 1000 عملها المندوب (أ) -> عمولة بيع 10، تحصيل 0
        $creditSaleRes = $this->postJson('/api/sales', [
            'invoice_type' => 'sale',
            'store_id'     => $this->store->id,
            'customer_id'  => $customerId,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'credit',
            'subtotal'     => 1000,
            'grand_total'  => 1000,
            'items'        => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 10,
                'unit_price'   => 100,
                'subtotal'     => 1000,
                'grand_total'  => 1000,
            ]],
        ])->assertCreated();

        $creditSaleId = $creditSaleRes->json('data.id');
        $creditSaleRes->assertJsonPath('data.sales_representative_id', $repA['id'])
            ->assertJsonPath('data.sales_commission_rate', 1)
            ->assertJsonPath('data.sales_commission_amount', 10)
            ->assertJsonPath('data.collection_representative_id', null)
            ->assertJsonPath('data.commission_amount', 0)
            ->assertJsonPath('data.total_commission_amount', 10);

        $this->assertEquals(10.0, (float) SalesRepresentative::findOrFail($repA['id'])->current_balance);
        $this->assertEquals(0.0, (float) SalesRepresentative::findOrFail($repB['id'])->current_balance);

        // 2. سند قبض بـ 1000 حصّله المندوب (ب) -> عمولة تحصيل 25 للمندوب (ب)
        $customerAccount = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();
        $treasuryAccount = Account::where('code', Account::CODE_TREASURY)->firstOrFail();

        $this->postJson('/api/vouchers', [
            'voucher_type'            => 'receipt',
            'account_id'              => $customerAccount->id,
            'sub_ledger_type'         => 'customer',
            'sub_ledger_id'           => $customerId,
            'sales_representative_id' => $repB['id'],
            'payment_method'          => 'cash',
            'fund_account_id'         => $treasuryAccount->id,
            'treasury_id'             => $this->treasury->id,
            'amount'                  => 1000,
            'voucher_date'            => now()->toDateString(),
        ])->assertCreated()
            ->assertJsonPath('data.commission_amount', 25);

        $this->assertEquals(10.0, (float) SalesRepresentative::findOrFail($repA['id'])->current_balance);
        $this->assertEquals(25.0, (float) SalesRepresentative::findOrFail($repB['id'])->current_balance);

        // 3. فاتورة جزئية بـ 1000 (400 كاش + 600 آجل): عملها (أ) وحصّل الكاش (ب)
        //    -> عمولة بيع 10 للمندوب (أ) + عمولة تحصيل 10 (2.5% × 400) للمندوب (ب)
        $splitSaleRes = $this->postJson('/api/sales', [
            'invoice_type'                 => 'sale',
            'store_id'                     => $this->store->id,
            'treasury_id'                  => $this->treasury->id,
            'customer_id'                  => $customerId,
            'sales_representative_id'      => $repA['id'],
            'collection_representative_id' => $repB['id'],
            'invoice_date'                 => now()->toDateString(),
            'payment_type'                 => 'credit',
            'cash_amount'                  => 400,
            'bank_amount'                  => 0,
            'subtotal'                     => 1000,
            'grand_total'                  => 1000,
            'items'                        => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 10,
                'unit_price'   => 100,
                'subtotal'     => 1000,
                'grand_total'  => 1000,
            ]],
        ])->assertCreated();

        $splitSaleId = $splitSaleRes->json('data.id');
        $splitSaleRes->assertJsonPath('data.sales_representative_id', $repA['id'])
            ->assertJsonPath('data.sales_commission_amount', 10)
            ->assertJsonPath('data.collection_representative_id', $repB['id'])
            ->assertJsonPath('data.commission_rate', 2.5)
            ->assertJsonPath('data.commission_amount', 10)
            ->assertJsonPath('data.total_commission_amount', 20);

        $this->assertEquals(20.0, (float) SalesRepresentative::findOrFail($repA['id'])->current_balance);
        $this->assertEquals(35.0, (float) SalesRepresentative::findOrFail($repB['id'])->current_balance);

        // 4. فاتورة نقدية بـ 1000 عملها (أ) ودفع العميل مباشرة بالمعرض (collection_representative_id = null صراحةً)
        $directStoreSaleRes = $this->postJson('/api/sales', [
            'invoice_type'                 => 'sale',
            'store_id'                     => $this->store->id,
            'treasury_id'                  => $this->treasury->id,
            'customer_id'                  => $customerId,
            'sales_representative_id'      => $repA['id'],
            'collection_representative_id' => null,
            'invoice_date'                 => now()->toDateString(),
            'payment_type'                 => 'cash',
            'subtotal'                     => 1000,
            'grand_total'                  => 1000,
            'items'                        => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 10,
                'unit_price'   => 100,
                'subtotal'     => 1000,
                'grand_total'  => 1000,
            ]],
        ])->assertCreated();

        $directStoreSaleRes->assertJsonPath('data.sales_commission_amount', 10)
            ->assertJsonPath('data.collection_representative_id', null)
            ->assertJsonPath('data.commission_amount', 0);

        // رصيد (أ) أصبح 30
        $this->assertEquals(30.0, (float) SalesRepresentative::findOrFail($repA['id'])->current_balance);

        // 5. مرتجع آجل بـ 200 على الفاتورة الآجلة (1) -> يعكس عمولة بيع 2 فقط من (أ)
        $this->postJson('/api/sales', [
            'invoice_type' => 'return',
            'parent_id'    => $creditSaleId,
            'store_id'     => $this->store->id,
            'customer_id'  => $customerId,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'credit',
            'subtotal'     => 200,
            'grand_total'  => 200,
            'items'        => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 2,
                'unit_price'   => 100,
                'subtotal'     => 200,
                'grand_total'  => 200,
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.sales_commission_amount', 2)
            ->assertJsonPath('data.commission_amount', 0);

        // رصيد (أ) = 30 - 2 = 28
        $this->assertEquals(28.0, (float) SalesRepresentative::findOrFail($repA['id'])->current_balance);

        // 6. مرتجع نقدي بـ 200 على الفاتورة الجزئية (3) -> يعكس بيع 2 من (أ) وتحصيل 5 من (ب)
        $this->postJson('/api/sales', [
            'invoice_type' => 'return',
            'parent_id'    => $splitSaleId,
            'store_id'     => $this->store->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $customerId,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 200,
            'grand_total'  => 200,
            'items'        => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 2,
                'unit_price'   => 100,
                'subtotal'     => 200,
                'grand_total'  => 200,
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.sales_representative_id', $repA['id'])
            ->assertJsonPath('data.sales_commission_amount', 2)
            ->assertJsonPath('data.collection_representative_id', $repB['id'])
            ->assertJsonPath('data.commission_amount', 5);

        // الأرصدة النهائية: أ = 26، ب = 30، وإجمالي 2105 = 56، ومصروف 4105 = 56
        $this->assertEquals(26.0, (float) SalesRepresentative::findOrFail($repA['id'])->current_balance);
        $this->assertEquals(30.0, (float) SalesRepresentative::findOrFail($repB['id'])->current_balance);

        $repsLedger = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->firstOrFail();
        $repsExpense = Account::where('code', Account::CODE_SALES_REP_COMMISSIONS)->firstOrFail();
        $this->assertEquals(56.0, (float) $repsLedger->current_balance);
        $this->assertEquals(56.0, (float) $repsExpense->current_balance);

        // 7. التحقق من تطابق كشف حساب كل مندوب مع رصيده في 2105
        $statementA = $this->getJson("/api/sales-representatives/{$repA['id']}/statement")->assertOk();
        $statementA->assertJsonPath('data.summary.earned_sales_commission', 26)
            ->assertJsonPath('data.summary.earned_collection_commission', 0)
            ->assertJsonPath('data.summary.earned_commission', 26)
            ->assertJsonPath('data.summary.current_balance', 26);

        $statementB = $this->getJson("/api/sales-representatives/{$repB['id']}/statement")->assertOk();
        $statementB->assertJsonPath('data.summary.earned_sales_commission', 0)
            ->assertJsonPath('data.summary.earned_collection_commission', 30)
            ->assertJsonPath('data.summary.earned_commission', 30)
            ->assertJsonPath('data.summary.total_collected_amount', 1200)
            ->assertJsonPath('data.summary.current_balance', 30);

        // 8. التحقق من تقرير أداء المناديب
        $perfRes = $this->getJson('/api/reports/sales/representatives-performance')->assertOk();
        $perfRes->assertJsonPath('summary.total_earned_sales_commission', 26)
            ->assertJsonPath('summary.total_earned_collection_commission', 30)
            ->assertJsonPath('summary.total_earned_commission', 56);

        $rowsById = collect($perfRes->json('data'))->keyBy('sales_representative_id');
        $this->assertEquals(26.0, (float) $rowsById[$repA['id']]['earned_sales_commission']);
        $this->assertEquals(0.0, (float) $rowsById[$repA['id']]['earned_collection_commission']);
        $this->assertEquals(0.0, (float) $rowsById[$repA['id']]['net_collections']);

        $this->assertEquals(0.0, (float) $rowsById[$repB['id']]['earned_sales_commission']);
        $this->assertEquals(30.0, (float) $rowsById[$repB['id']]['earned_collection_commission']);
        $this->assertEquals(1200.0, (float) $rowsById[$repB['id']]['net_collections']);
    }

    public function test_backward_compatible_cash_sale_legacy_return_protection_and_collector_delete_guard(): void
    {
        $this->enableRepresentatives();

        $repA = $this->postJson('/api/sales-representatives', [
            'name'                  => 'مندوب أ',
            'sales_commission_rate' => 1.5,
            'commission_rate'       => 2.0,
        ])->assertCreated()->json('data');

        $repCollectorOnly = $this->postJson('/api/sales-representatives', [
            'name'                  => 'مندوب تحصيل فقط',
            'sales_commission_rate' => 0.0,
            'commission_rate'       => 3.0,
        ])->assertCreated()->json('data');

        $customerId = $this->postJson('/api/customers', [
            'name'                    => 'عميل تجريبي',
            'sales_representative_id' => $repA['id'],
        ])->assertCreated()->json('data.id');

        // 1. طلب قديم لا يرسل مفتاح collection_representative_id -> نفس المندوب يأخذ عمولة البيع + التحصيل
        $cashSaleRes = $this->postJson('/api/sales', [
            'invoice_type' => 'sale',
            'store_id'     => $this->store->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $customerId,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 1000,
            'grand_total'  => 1000,
            'items'        => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 10,
                'unit_price'   => 100,
                'subtotal'     => 1000,
                'grand_total'  => 1000,
            ]],
        ])->assertCreated();

        $cashSaleRes->assertJsonPath('data.sales_representative_id', $repA['id'])
            ->assertJsonPath('data.collection_representative_id', $repA['id'])
            ->assertJsonPath('data.sales_commission_amount', 15)
            ->assertJsonPath('data.commission_amount', 20)
            ->assertJsonPath('data.total_commission_amount', 35);

        // 2. محاكاة فاتورة قديمة لم تكن تحمل sales_commission_rate (null) ثم إرجاعها بعد تفعيل النسبة
        $legacySale = Sale::findOrFail($cashSaleRes->json('data.id'));
        $legacySale->update([
            'sales_commission_rate'   => null,
            'sales_commission_amount' => 0.00,
        ]);

        $this->postJson('/api/sales', [
            'invoice_type' => 'return',
            'parent_id'    => $legacySale->id,
            'store_id'     => $this->store->id,
            'customer_id'  => $customerId,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'credit',
            'subtotal'     => 500,
            'grand_total'  => 500,
            'items'        => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 5,
                'unit_price'   => 100,
                'subtotal'     => 500,
                'grand_total'  => 500,
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.sales_commission_rate', 0)
            ->assertJsonPath('data.sales_commission_amount', 0)
            ->assertJsonPath('data.commission_amount', 0);

        // 3. حماية حذف مندوب مرتبط كـ collection_representative_id فقط
        $this->postJson('/api/sales', [
            'invoice_type'                 => 'sale',
            'store_id'                     => $this->store->id,
            'treasury_id'                  => $this->treasury->id,
            'customer_id'                  => $customerId,
            'sales_representative_id'      => null,
            'collection_representative_id' => $repCollectorOnly['id'],
            'invoice_date'                 => now()->toDateString(),
            'payment_type'                 => 'cash',
            'subtotal'                     => 500,
            'grand_total'                  => 500,
            'items'                        => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 5,
                'unit_price'   => 100,
                'subtotal'     => 500,
                'grand_total'  => 500,
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.sales_commission_amount', 0)
            ->assertJsonPath('data.commission_amount', 15);

        $this->deleteJson("/api/sales-representatives/{$repCollectorOnly['id']}")
            ->assertStatus(422);
    }
}
