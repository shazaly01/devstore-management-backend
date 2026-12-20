<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Bank;
use App\Models\Category;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Treasury;
use App\Models\Unit;
use App\Models\User;
use App\Models\Voucher;
use App\Services\LicenseService;
use App\Services\SubLedgerOpeningBalanceService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserScopeIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $branchOneUser;
    private CostCenter $ccOne;
    private CostCenter $ccTwo;
    private Store $storeOne;
    private Store $storeTwo;
    private Treasury $mainTreasury;
    private Treasury $branchTreasury;
    private Bank $bankOne;
    private Bank $bankTwo;
    private Customer $sharedCustomer;
    private Supplier $sharedSupplier;
    private Item $item;
    private ItemUnit $itemUnit;
    private Account $customerAccount;
    private Account $treasuryAccount;
    private Account $bankAccount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            PermissionSeeder::class,
            FinancialStructureSeeder::class,
        ]);

        $this->mock(LicenseService::class, function ($mock) {
            $mock->shouldReceive('getStatus')->andReturn([
                'is_read_only' => false,
                'status'       => 'active',
                'message'      => 'active',
            ]);
            $mock->shouldReceive('ensureActiveLicense')->andReturnNull();
        });

        $this->admin = User::factory()->create([
            'cost_center_id' => null,
            'store_id'       => null,
            'treasury_id'    => null,
            'bank_id'        => null,
        ]);
        $this->admin->assignRole('Admin');
        Sanctum::actingAs($this->admin, ['*']);

        $this->customerAccount = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();
        $this->treasuryAccount = Account::where('code', Account::CODE_TREASURY)->firstOrFail();
        $this->bankAccount     = Account::where('code', Account::CODE_BANKS)->firstOrFail();
        $supplierAccount       = Account::where('code', Account::CODE_SUPPLIERS)->firstOrFail();
        $inventoryAccount      = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();

        $this->ccOne = CostCenter::create(['code' => 'CC-1', 'name' => 'فرع السوق', 'is_active' => true]);
        $this->ccTwo = CostCenter::create(['code' => 'CC-2', 'name' => 'فرع التخصصي', 'is_active' => true]);

        $this->storeOne = Store::create(['name' => 'مخزن السوق', 'account_id' => $inventoryAccount->id, 'is_active' => true]);
        $this->storeTwo = Store::create(['name' => 'مخزن التخصصي', 'account_id' => $inventoryAccount->id, 'is_active' => true]);

        $this->mainTreasury = Treasury::create([
            'name'            => 'الخزينة الرئيسية',
            'account_id'      => $this->treasuryAccount->id,
            'opening_balance' => 0.00,
            'current_balance' => 0.00,
            'is_active'       => true,
        ]);
        $this->branchTreasury = Treasury::create([
            'name'            => 'خزينة السوق',
            'account_id'      => $this->treasuryAccount->id,
            'opening_balance' => 0.00,
            'current_balance' => 0.00,
            'is_active'       => true,
        ]);

        // إضافة رصيد افتتاحي للخزينة الفرعية بقيد بدون cost_center_id لمحاكاة الواقع
        app(SubLedgerOpeningBalanceService::class)->syncOpeningBalance($this->branchTreasury, 1000.00);
        app(SubLedgerOpeningBalanceService::class)->syncOpeningBalance($this->mainTreasury, 5000.00);

        $this->bankOne = Bank::create([
            'name'            => 'بنك السوق',
            'account_id'      => $this->bankAccount->id,
            'opening_balance' => 0.00,
            'current_balance' => 0.00,
            'is_active'       => true,
        ]);
        $this->bankTwo = Bank::create([
            'name'            => 'بنك التخصصي',
            'account_id'      => $this->bankAccount->id,
            'opening_balance' => 0.00,
            'current_balance' => 0.00,
            'is_active'       => true,
        ]);

        $this->sharedCustomer = Customer::create([
            'name'            => 'عميل مشترك',
            'account_id'      => $this->customerAccount->id,
            'opening_balance' => 0.00,
            'current_balance' => 0.00,
        ]);

        $this->sharedSupplier = Supplier::create([
            'name'            => 'مورد مشترك',
            'account_id'      => $supplierAccount->id,
            'opening_balance' => 0.00,
            'current_balance' => 0.00,
        ]);

        $category = Category::create(['name' => 'عام']);
        $unit = Unit::create(['name' => 'قطعة']);
        $this->item = Item::create([
            'name'         => 'صنف تجريبي',
            'category_id'  => $category->id,
            'base_unit_id' => $unit->id,
            'item_type'    => 'product',
        ]);
        $this->itemUnit = ItemUnit::create([
            'item_id'           => $this->item->id,
            'unit_id'           => $unit->id,
            'conversion_factor' => 1,
            'cost'              => 50,
            'price'             => 100,
        ]);

        $this->branchOneUser = User::factory()->create([
            'cost_center_id' => $this->ccOne->id,
            'store_id'       => $this->storeOne->id,
            'treasury_id'    => $this->branchTreasury->id,
            'bank_id'        => $this->bankOne->id,
        ]);
        $this->branchOneUser->assignRole('Admin');
    }

    public function test_auth_user_endpoint_includes_operational_bindings(): void
    {
        Sanctum::actingAs($this->branchOneUser, ['*']);

        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('cost_center.id', $this->ccOne->id)
            ->assertJsonPath('store.id', $this->storeOne->id)
            ->assertJsonPath('treasury.id', $this->branchTreasury->id)
            ->assertJsonPath('bank.id', $this->bankOne->id);
    }

    public function test_purchase_and_sale_scoping_forces_store_and_blocks_cross_branch_access(): void
    {
        // إنشاء مشتريات في فرع 2 بواسطة الأدمن
        Sanctum::actingAs($this->admin, ['*']);
        $purchaseTwoId = $this->postJson('/api/purchases', [
            'invoice_type'   => 'purchase',
            'store_id'       => $this->storeTwo->id,
            'cost_center_id' => $this->ccTwo->id,
            'supplier_id'    => $this->sharedSupplier->id,
            'invoice_date'   => '2026-12-10',
            'payment_type'   => 'credit',
            'subtotal'       => 500,
            'grand_total'    => 500,
            'items'          => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 10,
                'unit_cost'    => 50,
                'subtotal'     => 500,
                'grand_total'  => 500,
            ]],
        ])->assertCreated()->json('data.id');

        // موظف فرع 1 يحاول الشراء في مخزن ومركز وخزنة فرع 2 => يُجبر على بياناته
        Sanctum::actingAs($this->branchOneUser, ['*']);
        $purchaseOneResp = $this->postJson('/api/purchases', [
            'invoice_type'   => 'purchase',
            'store_id'       => $this->storeTwo->id,
            'cost_center_id' => $this->ccTwo->id,
            'treasury_id'    => $this->mainTreasury->id,
            'supplier_id'    => $this->sharedSupplier->id,
            'invoice_date'   => '2026-12-11',
            'payment_type'   => 'cash',
            'subtotal'       => 200,
            'grand_total'    => 200,
            'items'          => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 4,
                'unit_cost'    => 50,
                'subtotal'     => 200,
                'grand_total'  => 200,
            ]],
        ])->assertCreated();

        $purchaseOneId = $purchaseOneResp->json('data.id');
        $this->assertDatabaseHas('purchases', [
            'id'             => $purchaseOneId,
            'store_id'       => $this->storeOne->id,
            'cost_center_id' => $this->ccOne->id,
            'treasury_id'    => $this->branchTreasury->id,
        ]);

        // قائمة المشتريات تظهر فاتورة فرع 1 فقط حتى مع تمرير store_id=2
        $listIds = collect($this->getJson("/api/purchases?store_id={$this->storeTwo->id}")->assertOk()->json('data'))
            ->pluck('id')
            ->all();
        $this->assertSame([$purchaseOneId], $listIds);

        // الوصول المباشر لفاتورة فرع 2 مرفوض بـ 403
        $this->getJson("/api/purchases/{$purchaseTwoId}")->assertForbidden();

        // عمل مرتجع على فاتورة فرع 2 مرفوض بـ 422
        $this->postJson('/api/purchases', [
            'invoice_type' => 'return',
            'parent_id'    => $purchaseTwoId,
            'supplier_id'  => $this->sharedSupplier->id,
            'invoice_date' => '2026-12-12',
            'payment_type' => 'credit',
            'subtotal'     => 50,
            'grand_total'  => 50,
            'items'        => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 1,
                'unit_cost'    => 50,
                'subtotal'     => 50,
                'grand_total'  => 50,
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['parent_id']);
    }

    public function test_voucher_transfer_to_main_treasury_allowed_while_receipt_and_balances_are_blocked(): void
    {
        Sanctum::actingAs($this->branchOneUser, ['*']);

        // 1. التحويل (سند صرف) من خزينة الفرع إلى الخزينة الرئيسية مسموح مع تثبيت خزينة الصرف
        $transferResp = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'payment',
            'account_id'      => $this->treasuryAccount->id,
            'cost_center_id'  => $this->ccTwo->id,
            'sub_ledger_type' => 'treasury',
            'sub_ledger_id'   => $this->mainTreasury->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->mainTreasury->id,
            'amount'          => 300,
            'voucher_date'    => '2026-12-15',
            'notes'           => 'تحويل للخزينة الرئيسية',
        ])->assertCreated();

        $transferId = $transferResp->json('data.id');
        $this->assertDatabaseHas('vouchers', [
            'id'             => $transferId,
            'treasury_id'    => $this->branchTreasury->id,
            'cost_center_id' => $this->ccOne->id,
            'sub_ledger_id'  => $this->mainTreasury->id,
        ]);

        // 2. سند قبض/سحب من الخزينة الرئيسية ممنوع (422)
        $this->postJson('/api/vouchers', [
            'voucher_type'    => 'receipt',
            'account_id'      => $this->treasuryAccount->id,
            'sub_ledger_type' => 'treasury',
            'sub_ledger_id'   => $this->mainTreasury->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->branchTreasury->id,
            'amount'          => 100,
            'voucher_date'    => '2026-12-15',
        ])->assertUnprocessable()->assertJsonValidationErrors(['sub_ledger_id']);

        // 3. سند بنكي لفرع 1 يظهر بجانب السند النقدي (لا يتقاطعان خطأ)
        $bankVoucherId = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'receipt',
            'account_id'      => $this->customerAccount->id,
            'sub_ledger_type' => 'customer',
            'sub_ledger_id'   => $this->sharedCustomer->id,
            'payment_method'  => 'bank',
            'fund_account_id' => $this->bankAccount->id,
            'bank_id'         => $this->bankTwo->id,
            'amount'          => 150,
            'voucher_date'    => '2026-12-15',
        ])->assertCreated()->json('data.id');

        $voucherIds = collect($this->getJson('/api/vouchers')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($transferId, $voucherIds);
        $this->assertContains($bankVoucherId, $voucherIds);

        // 4. قائمة الخزائن تعرض الخزينة الرئيسية بدون رصيدها، وتخفي رصيد الحساب التجميعي 1101
        $treasuries = collect($this->getJson('/api/treasuries')->assertOk()->json('data'))->keyBy('id');
        $this->assertNull($treasuries[$this->mainTreasury->id]['opening_balance']);
        $this->assertNull($treasuries[$this->mainTreasury->id]['current_balance']);
        $this->assertNull($treasuries[$this->mainTreasury->id]['account']['current_balance']);
        $this->assertEquals(700.0, (float) $treasuries[$this->branchTreasury->id]['current_balance']);

        $this->getJson("/api/treasuries/{$this->mainTreasury->id}")->assertForbidden();
        $this->getJson("/api/banks/{$this->bankTwo->id}")->assertForbidden();
        $this->getJson("/api/stores/{$this->storeTwo->id}")->assertForbidden();
        $this->getJson("/api/cost-centers/{$this->ccTwo->id}")->assertForbidden();

        // 5. قائمة المخازن ومراكز التكلفة تحتوي فقط على المعين للمستخدم
        $storeIds = collect($this->getJson('/api/stores')->assertOk()->json('data'))->pluck('id')->all();
        $ccIds = collect($this->getJson('/api/cost-centers')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$this->storeOne->id], $storeIds);
        $this->assertSame([$this->ccOne->id], $ccIds);

        // 6. التدفقات النقدية لفرع 1 تشمل رصيده الافتتاحي (1000) + القبض البنكي (150) = 1150، والتحويل للخزينة الرئيسية كخروج نقدي (300) دون خلط رصيد الخزينة الرئيسية (5000)
        $cashFlow = $this->getJson('/api/reports/financial/cash-flow')->assertOk();
        $this->assertEquals(300.0, (float) $cashFlow->json('grandSummary.total_outflows'));
        $this->assertEquals(1150.0, (float) $cashFlow->json('grandSummary.total_inflows'));
        $this->assertEquals(850.0, (float) $cashFlow->json('grandSummary.closing_cash_balance'));
    }

    public function test_sub_ledger_statement_shows_branch_credit_sales_preserves_treasury_opening_and_blocks_other_treasury(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        // فاتورة مبيعات آجلة فرع 1 (400) وفرع 2 (900) لنفس العميل المشترك
        $this->postJson('/api/sales', [
            'invoice_type'   => 'sale',
            'store_id'       => $this->storeOne->id,
            'cost_center_id' => $this->ccOne->id,
            'customer_id'    => $this->sharedCustomer->id,
            'invoice_date'   => '2026-12-12',
            'payment_type'   => 'credit',
            'subtotal'       => 400,
            'grand_total'    => 400,
            'items'          => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 4,
                'unit_price'   => 100,
                'subtotal'     => 400,
                'grand_total'  => 400,
            ]],
        ])->assertCreated();

        $this->postJson('/api/sales', [
            'invoice_type'   => 'sale',
            'store_id'       => $this->storeTwo->id,
            'cost_center_id' => $this->ccTwo->id,
            'customer_id'    => $this->sharedCustomer->id,
            'invoice_date'   => '2026-12-13',
            'payment_type'   => 'credit',
            'subtotal'       => 900,
            'grand_total'    => 900,
            'items'          => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 9,
                'unit_price'   => 100,
                'subtotal'     => 900,
                'grand_total'  => 900,
            ]],
        ])->assertCreated();

        Sanctum::actingAs($this->branchOneUser, ['*']);

        // 1. كشف حساب العميل يظهر مبيعات فرع 1 فقط (400) رغم أن cost_center_id = NULL على سطر العميل
        $custStatement = $this->getJson("/api/reports/financial/sub-ledger?sub_ledger_type=customer&sub_ledger_id={$this->sharedCustomer->id}&cost_center_id={$this->ccTwo->id}")
            ->assertOk();
        $this->assertEquals(400.0, (float) $custStatement->json('grandSummary.closing_balance'));
        $this->assertCount(1, $custStatement->json('data'));

        // 2. ملخص العملاء يظهر 400، ويخفي stored_current_balance الإجمالي (1300)، ويظل متطابقاً محاسبياً
        $custSummary = $this->getJson('/api/reports/financial/sub-ledger-summary?sub_ledger_type=customer')
            ->assertOk();
        $this->assertEquals(400.0, (float) $custSummary->json('data.0.closing_balance'));
        $this->assertNull($custSummary->json('data.0.stored_current_balance'));
        $this->assertTrue((bool) $custSummary->json('grandSummary.is_reconciled'));

        // 3. كشف حساب خزينة الفرع يحافظ على الرصيد الافتتاحي (1000) رغم أن قيده بدون cost_center_id
        $treasuryStatement = $this->getJson("/api/reports/financial/sub-ledger?sub_ledger_type=treasury&sub_ledger_id={$this->branchTreasury->id}")
            ->assertOk();
        $this->assertEquals(1000.0, (float) $treasuryStatement->json('grandSummary.closing_balance'));

        // 4. كشف حساب الخزينة الرئيسية مرفوض تماماً (403)
        $this->getJson("/api/reports/financial/sub-ledger?sub_ledger_type=treasury&sub_ledger_id={$this->mainTreasury->id}")
            ->assertForbidden();

        // 5. كشف الحساب عبر AccountController يحترم العزل ويخفي الرصيد الإجمالي العام
        $accStatement = $this->getJson("/api/accounts/{$this->customerAccount->id}/statement?cost_center_id={$this->ccTwo->id}")
            ->assertOk();
        $this->assertNull($accStatement->json('account.current_balance'));
        $this->assertCount(1, $accStatement->json('statement'));
        $this->assertEquals(400.0, (float) $accStatement->json('statement.0.debit'));

        // 6. تقرير مبيعات الأصناف يعزل على فرع ومخزن المستخدم
        $salesSummary = $this->getJson("/api/reports/sales/items-summary?store_id={$this->storeTwo->id}")
            ->assertOk();
        $this->assertEquals(400.0, (float) $salesSummary->json('summary.total_net_sales'));
    }

    public function test_installments_and_excess_distribution_are_isolated_by_branch(): void
    {
        Setting::set('sales_enable_installments', true);
        Sanctum::actingAs($this->admin, ['*']);

        $saleOneId = $this->postJson('/api/sales', [
            'invoice_type'   => 'sale',
            'store_id'       => $this->storeOne->id,
            'cost_center_id' => $this->ccOne->id,
            'customer_id'    => $this->sharedCustomer->id,
            'invoice_date'   => '2026-12-10',
            'payment_type'   => 'credit',
            'subtotal'       => 300,
            'grand_total'    => 300,
            'items'          => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 3,
                'unit_price'   => 100,
                'subtotal'     => 300,
                'grand_total'  => 300,
            ]],
            'installments'   => [
                ['due_date' => '2026-12-20', 'amount' => 150, 'label' => 'قسط 1'],
                ['due_date' => '2026-12-27', 'amount' => 150, 'label' => 'قسط 2'],
            ],
        ])->assertCreated()->json('data.id');

        $saleTwoId = $this->postJson('/api/sales', [
            'invoice_type'   => 'sale',
            'store_id'       => $this->storeTwo->id,
            'cost_center_id' => $this->ccTwo->id,
            'customer_id'    => $this->sharedCustomer->id,
            'invoice_date'   => '2026-12-09',
            'payment_type'   => 'credit',
            'subtotal'       => 400,
            'grand_total'    => 400,
            'items'          => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 4,
                'unit_price'   => 100,
                'subtotal'     => 400,
                'grand_total'  => 400,
            ]],
            'installments'   => [
                ['due_date' => '2026-12-15', 'amount' => 400, 'label' => 'قسط فرع 2'],
            ],
        ])->assertCreated()->json('data.id');

        $branchOneInst = SaleInstallment::where('sale_id', $saleOneId)->orderBy('installment_number')->firstOrFail();
        $branchTwoInst = SaleInstallment::where('sale_id', $saleTwoId)->firstOrFail();

        Sanctum::actingAs($this->branchOneUser, ['*']);

        // 1. قائمة الأقساط وتقرير المديونيات الأسبوعي يظهران فرع 1 فقط ويخفيان الرصيد الإجمالي للعميل
        $list = $this->getJson('/api/installments?tab=all')->assertOk();
        $this->assertCount(2, $list->json('data'));

        $weekly = $this->getJson('/api/installments/weekly-debt-report')->assertOk();
        $this->assertEquals(300.0, (float) $weekly->json('data.totals.total_scheduled_debt'));
        $this->assertNull($weekly->json('data.customers.0.current_balance'));

        // 2. منع عرض أو تحصيل قسط فرع 2
        $this->getJson("/api/installments/{$branchTwoInst->id}")->assertForbidden();
        $this->postJson("/api/installments/{$branchTwoInst->id}/collect", [
            'payment_method' => 'cash',
            'treasury_id'    => $this->branchTreasury->id,
            'amount'         => 100,
            'payment_date'   => '2026-12-20',
        ])->assertUnprocessable()->assertJsonValidationErrors(['installment']);

        // 3. توزيع الفائض بمبلغ 300 على فرع 1 يسدّد قسطي فرع 1 فقط ولا يمس قسط فرع 2
        $this->postJson("/api/installments/{$branchOneInst->id}/collect", [
            'payment_method'    => 'cash',
            'treasury_id'       => $this->mainTreasury->id,
            'amount'            => 300,
            'payment_date'      => '2026-12-20',
            'distribute_excess' => true,
        ])->assertCreated()
          ->assertJsonPath('data.settled_installments_count', 2)
          ->assertJsonPath('data.voucher.treasury_id', $this->branchTreasury->id);

        $this->assertEquals(400.0, (float) $branchTwoInst->fresh()->remaining_amount);
    }

    public function test_unscoped_admin_keeps_full_access_and_balances(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $treasuries = collect($this->getJson('/api/treasuries')->assertOk()->json('data'))->keyBy('id');
        $this->assertEquals(5000.0, (float) $treasuries[$this->mainTreasury->id]['current_balance']);
        $this->assertEquals(1000.0, (float) $treasuries[$this->branchTreasury->id]['current_balance']);
        $this->assertNotNull($treasuries[$this->mainTreasury->id]['account']['current_balance']);
        $this->getJson("/api/treasuries/{$this->mainTreasury->id}")->assertOk();
        $this->getJson("/api/stores/{$this->storeTwo->id}")->assertOk();
        $this->getJson("/api/cost-centers/{$this->ccTwo->id}")->assertOk();
    }

    public function test_inventory_reports_and_warehouse_documents_are_scoped_by_store(): void
    {
        Sanctum::actingAs($this->admin, ['*']);

        $opOneId = $this->postJson('/api/opening-stocks', [
            'store_id'     => $this->storeOne->id,
            'opening_date' => '2026-12-01',
            'items'        => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 5,
                'unit_cost'    => 50,
            ]],
        ])->assertCreated()->json('data.id');

        $opTwoId = $this->postJson('/api/opening-stocks', [
            'store_id'     => $this->storeTwo->id,
            'opening_date' => '2026-12-01',
            'items'        => [[
                'item_id'      => $this->item->id,
                'item_unit_id' => $this->itemUnit->id,
                'quantity'     => 20,
                'unit_cost'    => 50,
            ]],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->branchOneUser, ['*']);

        // تقارير المخزون تعزل على مخزن المستخدم حتى لو أرسل store_id لمخزن آخر
        $currentStock = $this->getJson("/api/reports/inventory/current-stock?store_id={$this->storeTwo->id}")->assertOk();
        $this->assertCount(1, $currentStock->json('data'));
        $this->assertEquals($this->storeOne->id, $currentStock->json('data.0.store_id'));
        $this->assertEquals(5.0, (float) $currentStock->json('data.0.current_quantity_base'));

        $valuation = $this->getJson("/api/reports/inventory/valuation?store_id={$this->storeTwo->id}")->assertOk();
        $this->assertEquals(250.0, (float) $valuation->json('total_inventory_value'));

        $stockCard = $this->getJson("/api/reports/inventory/stock-card?item_id={$this->item->id}&store_id={$this->storeTwo->id}")->assertOk();
        $this->assertEquals(5.0, (float) $stockCard->json('meta.closing_balance'));

        // مستندات بضاعة أول المدة
        $opIds = collect($this->getJson("/api/opening-stocks?store_id={$this->storeTwo->id}")->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$opOneId], $opIds);
        $this->getJson("/api/opening-stocks/{$opTwoId}")->assertForbidden();
    }
}
