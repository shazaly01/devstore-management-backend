<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Bank;
use App\Models\Category;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\PriceList;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Treasury;
use App\Models\Unit;
use App\Models\User;
use App\Services\LicenseService;
use Carbon\Carbon;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LookupEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;
    private User $scopedCashier;
    private User $noPermUser;
    private User $superAdmin;
    private Store $storeOne;
    private Store $storeTwo;
    private CostCenter $ccOne;
    private CostCenter $ccTwo;
    private Treasury $treasury;
    private Bank $bank;
    private Customer $customer;
    private Category $category;
    private Item $inStockItem;
    private Item $outOfStockItem;
    private ItemUnit $inStockUnit;
    private SalesRepresentative $rep;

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

        Setting::set('inventory_enable_batches', true);
        Setting::set('sales_enable_representatives', true);

        $inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();
        $customerAccount  = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();
        $supplierAccount  = Account::where('code', Account::CODE_SUPPLIERS)->firstOrFail();
        $treasuryAccount  = Account::where('code', Account::CODE_TREASURY)->firstOrFail();
        $bankAccount      = Account::where('code', Account::CODE_BANKS)->firstOrFail();
        $repAccount       = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->firstOrFail();

        $this->ccOne = CostCenter::create(['code' => 'CC-1', 'name' => 'الفرع الرئيسي', 'is_active' => true]);
        $this->ccTwo = CostCenter::create(['code' => 'CC-2', 'name' => 'الفرع الثاني', 'is_active' => true]);

        $this->storeOne = Store::create(['name' => 'مخزن 1', 'account_id' => $inventoryAccount->id, 'is_active' => true]);
        $this->storeTwo = Store::create(['name' => 'مخزن 2', 'account_id' => $inventoryAccount->id, 'is_active' => true]);

        $this->treasury = Treasury::create([
            'name'            => 'خزينة رئيسية',
            'account_id'      => $treasuryAccount->id,
            'opening_balance' => 1500,
            'current_balance' => 2500,
            'is_active'       => true,
        ]);

        $this->bank = Bank::create([
            'name'            => 'بنك رئيسي',
            'account_number'  => '123456789',
            'iban'            => 'SD123456',
            'account_id'      => $bankAccount->id,
            'opening_balance' => 5000,
            'current_balance' => 9000,
            'is_active'       => true,
        ]);

        $this->rep = SalesRepresentative::create([
            'code'                  => 'REP-001',
            'name'                  => 'مندوب أول',
            'phone'                 => '0999000111',
            'email'                 => 'rep@example.com',
            'territory'             => 'الخرطوم',
            'commission_rate'       => 2.5,
            'sales_commission_rate' => 1.5,
            'account_id'            => $repAccount->id,
            'opening_balance'       => 100,
            'current_balance'       => 350,
            'is_active'             => true,
        ]);

        $priceList = PriceList::create(['name' => 'جملة', 'is_default' => false]);

        $this->customer = Customer::create([
            'name'                    => 'عميل مميز',
            'phone'                   => '0912345678',
            'email'                   => 'cust@example.com',
            'credit_limit'            => 50000,
            'opening_balance'         => 1000,
            'current_balance'         => 4500,
            'account_id'              => $customerAccount->id,
            'price_list_id'           => $priceList->id,
            'sales_representative_id' => $this->rep->id,
        ]);

        $supplier = Supplier::create([
            'name'            => 'مورد سري',
            'account_id'      => $supplierAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $this->category = Category::create([
            'name'      => 'أدوية',
            'is_active' => true,
        ]);

        $unit = Unit::create(['name' => 'علبة']);

        $this->inStockItem = Item::create([
            'name'                  => 'باراسيتامول',
            'item_type'             => 'storable',
            'category_id'           => $this->category->id,
            'base_unit_id'          => $unit->id,
            'profit_margin'         => 25,
            'min_margin_percentage' => 10,
            'is_active'             => true,
            'track_batches'         => true,
        ]);

        $this->inStockUnit = ItemUnit::create([
            'item_id'           => $this->inStockItem->id,
            'unit_id'           => $unit->id,
            'conversion_factor' => 1,
            'cost'              => 100,
            'foreign_cost'      => 2,
            'price'             => 150,
        ]);

        ItemStock::create([
            'item_id'          => $this->inStockItem->id,
            'store_id'         => $this->storeOne->id,
            'current_quantity' => 20,
            'reorder_level'    => 5,
        ]);

        ItemBatch::create([
            'item_id'          => $this->inStockItem->id,
            'store_id'         => $this->storeOne->id,
            'supplier_id'      => $supplier->id,
            'batch_number'     => 'BATCH-01',
            'expiry_date'      => Carbon::today()->addMonths(6)->toDateString(),
            'current_quantity' => 20,
            'unit_cost'        => 100,
            'is_active'        => true,
        ]);

        $this->outOfStockItem = Item::create([
            'name'          => 'صنف نافد',
            'item_type'     => 'storable',
            'category_id'   => $this->category->id,
            'base_unit_id'  => $unit->id,
            'is_active'     => true,
            'track_batches' => false,
        ]);

        ItemUnit::create([
            'item_id'           => $this->outOfStockItem->id,
            'unit_id'           => $unit->id,
            'conversion_factor' => 1,
            'cost'              => 50,
            'price'             => 80,
        ]);

        $cashierRole = Role::firstOrCreate(['name' => 'Sale Only Cashier', 'guard_name' => 'api']);
        $cashierRole->syncPermissions(['sale.create']);

        $this->cashier = User::factory()->create(['stock_control' => false]);
        $this->cashier->assignRole($cashierRole);

        $this->scopedCashier = User::factory()->create([
            'store_id'       => $this->storeOne->id,
            'cost_center_id' => $this->ccOne->id,
            'stock_control'  => true,
        ]);
        $this->scopedCashier->assignRole($cashierRole);

        $this->noPermUser = User::factory()->create();

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('Super Admin');
    }

    public function test_cashier_without_master_data_permissions_can_access_lookups_without_sensitive_fields_and_is_blocked_from_admin_routes(): void
    {
        Sanctum::actingAs($this->cashier, ['*']);

        // مسارات الإدارة تبقى محظورة بـ 403
        $this->getJson('/api/stores')->assertForbidden();
        $this->getJson('/api/items?store_id=' . $this->storeOne->id)->assertForbidden();
        $this->getJson('/api/customers')->assertForbidden();
        $this->getJson('/api/treasuries')->assertForbidden();
        $this->getJson('/api/banks')->assertForbidden();
        $this->getJson('/api/categories')->assertForbidden();
        $this->getJson('/api/cost-centers')->assertForbidden();
        $this->getJson('/api/sales-representatives')->assertForbidden();

        // المخازن
        $storesRes = $this->getJson('/api/lookups/stores')->assertOk();
        $this->assertCount(2, $storesRes->json('data'));
        $storesRes->assertJsonMissingPath('data.0.account');
        $storesRes->assertJsonMissingPath('data.0.account_id');

        // الأصناف مع التشغيلات (بدون التكلفة أو الهامش أو المورد)
        $itemsRes = $this->getJson('/api/lookups/items?store_id=' . $this->storeOne->id . '&all=true&for_sale=1')
            ->assertOk();
        $itemRow = collect($itemsRes->json('data'))->firstWhere('id', $this->inStockItem->id);
        $this->assertNotNull($itemRow);
        $this->assertArrayNotHasKey('profit_margin', $itemRow);
        $this->assertArrayNotHasKey('min_margin_percentage', $itemRow);
        $this->assertArrayNotHasKey('reorder_level', $itemRow);
        $this->assertArrayNotHasKey('cost', $itemRow['units'][0]);
        $this->assertArrayNotHasKey('foreign_cost', $itemRow['units'][0]);
        $this->assertEquals(110.0, $itemRow['units'][0]['min_allowed_price']);
        $this->assertNotEmpty($itemRow['batches']);
        $this->assertArrayNotHasKey('unit_cost', $itemRow['batches'][0]);
        $this->assertArrayNotHasKey('total_cost_value', $itemRow['batches'][0]);
        $this->assertArrayNotHasKey('supplier_id', $itemRow['batches'][0]);
        $this->assertArrayNotHasKey('supplier_name', $itemRow['batches'][0]);

        // تحديث المخزون اللحظي يرجع خريطة { item_id: qty }
        $refreshRes = $this->postJson('/api/lookups/items/refresh-stock', [
            'store_id' => $this->storeOne->id,
            'item_ids' => [$this->inStockItem->id],
        ])->assertOk();
        $this->assertEquals(20.0, (float) $refreshRes->json('data.' . $this->inStockItem->id));

        // العملاء مع دعم البحث برقم الهاتف وبدون أرصدة أو حد ائتماني
        $custRes = $this->getJson('/api/lookups/customers?search=0912345678')->assertOk();
        $this->assertCount(1, $custRes->json('data'));
        $custRow = $custRes->json('data.0');
        $this->assertEquals($this->customer->id, $custRow['id']);
        $this->assertArrayNotHasKey('current_balance', $custRow);
        $this->assertArrayNotHasKey('opening_balance', $custRow);
        $this->assertArrayNotHasKey('credit_limit', $custRow);
        $this->assertArrayNotHasKey('email', $custRow);
        $this->assertArrayNotHasKey('account', $custRow);

        // الخزائن والبنوك والتصنيفات ومراكز التكلفة والمناديب
        $treasuryRow = $this->getJson('/api/lookups/treasuries')->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('current_balance', $treasuryRow);
        $this->assertArrayNotHasKey('opening_balance', $treasuryRow);

        $bankRow = $this->getJson('/api/lookups/banks')->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('current_balance', $bankRow);
        $this->assertArrayNotHasKey('account_number', $bankRow);
        $this->assertArrayNotHasKey('iban', $bankRow);

        $this->getJson('/api/lookups/categories')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/lookups/cost-centers?active_only=1&leaf_only=1')->assertOk()->assertJsonCount(2, 'data');

        $repRow = $this->getJson('/api/lookups/sales-representatives')->assertOk()->json('data.0');
        $this->assertEquals(2.5, $repRow['commission_rate']);
        $this->assertEquals(1.5, $repRow['sales_commission_rate']);
        $this->assertArrayNotHasKey('current_balance', $repRow);
        $this->assertArrayNotHasKey('opening_balance', $repRow);
        $this->assertArrayNotHasKey('account', $repRow);

        // الكاشير يستطيع إصدار فاتورة بيع فعلية بنجاح بدون أي صلاحيات شاشات بيانات أساسية
        $this->postJson('/api/sales', [
            'invoice_type'   => 'sale',
            'status'         => 'confirmed',
            'store_id'       => $this->storeOne->id,
            'cost_center_id' => $this->ccOne->id,
            'treasury_id'    => $this->treasury->id,
            'customer_id'    => $this->customer->id,
            'invoice_date'   => Carbon::today()->toDateString(),
            'payment_type'   => 'cash',
            'subtotal'       => 150,
            'grand_total'    => 150,
            'items'          => [
                [
                    'item_id'      => $this->inStockItem->id,
                    'item_unit_id' => $this->inStockUnit->id,
                    'quantity'     => 1,
                    'unit_price'   => 150,
                    'subtotal'     => 150,
                    'grand_total'  => 150,
                ],
            ],
        ])->assertCreated();
    }

    public function test_scoped_cashier_respects_store_cost_center_and_stock_control(): void
    {
        Sanctum::actingAs($this->scopedCashier, ['*']);

        $stores = $this->getJson('/api/lookups/stores')->assertOk()->json('data');
        $this->assertCount(1, $stores);
        $this->assertEquals($this->storeOne->id, $stores[0]['id']);

        $centers = $this->getJson('/api/lookups/cost-centers?active_only=1&leaf_only=1')->assertOk()->json('data');
        $this->assertCount(1, $centers);
        $this->assertEquals($this->ccOne->id, $centers[0]['id']);

        $items = $this->getJson('/api/lookups/items?store_id=' . $this->storeOne->id . '&all=true&for_sale=1')
            ->assertOk()
            ->json('data');
        $itemIds = collect($items)->pluck('id')->all();
        $this->assertContains($this->inStockItem->id, $itemIds);
        $this->assertNotContains($this->outOfStockItem->id, $itemIds);
    }

    public function test_user_without_sales_or_view_permissions_is_forbidden(): void
    {
        Sanctum::actingAs($this->noPermUser, ['*']);

        $this->getJson('/api/lookups/stores')->assertForbidden();
        $this->getJson('/api/lookups/items?store_id=' . $this->storeOne->id)->assertForbidden();
        $this->postJson('/api/lookups/items/refresh-stock', [
            'store_id' => $this->storeOne->id,
            'item_ids' => [$this->inStockItem->id],
        ])->assertForbidden();
        $this->getJson('/api/lookups/customers')->assertForbidden();
        $this->getJson('/api/lookups/treasuries')->assertForbidden();
        $this->getJson('/api/lookups/banks')->assertForbidden();
        $this->getJson('/api/lookups/categories')->assertForbidden();
        $this->getJson('/api/lookups/cost-centers')->assertForbidden();
        $this->getJson('/api/lookups/sales-representatives')->assertForbidden();
    }

    public function test_super_admin_can_access_all_lookups(): void
    {
        Sanctum::actingAs($this->superAdmin, ['*']);

        $this->getJson('/api/lookups/stores')->assertOk();
        $this->getJson('/api/lookups/items?store_id=' . $this->storeOne->id)->assertOk();
        $this->postJson('/api/lookups/items/refresh-stock', [
            'store_id' => $this->storeOne->id,
            'item_ids' => [$this->inStockItem->id],
        ])->assertOk();
        $this->getJson('/api/lookups/customers')->assertOk();
        $this->getJson('/api/lookups/treasuries')->assertOk();
        $this->getJson('/api/lookups/banks')->assertOk();
        $this->getJson('/api/lookups/categories')->assertOk();
        $this->getJson('/api/lookups/cost-centers')->assertOk();
        $this->getJson('/api/lookups/sales-representatives')->assertOk();
    }
}
