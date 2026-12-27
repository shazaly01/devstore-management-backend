<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Bank;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Treasury;
use App\Models\Unit;
use App\Models\User;
use App\Services\LicenseService;
use App\Services\SaleService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WholesaleStorePolicyTest extends TestCase
{
    use RefreshDatabase;

    private Account $inventoryAccount;
    private Store $wholesaleStore;
    private Store $retailStore;
    private Unit $pieceUnit;
    private Unit $cartonUnit;
    private Item $item;
    private ItemUnit $pieceItemUnit;
    private ItemUnit $cartonItemUnit;
    private Customer $customer;
    private Supplier $supplier;
    private Treasury $treasury;
    private Bank $bank;
    private User $superAdmin;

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

        $this->inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();

        $this->wholesaleStore = Store::create([
            'name'           => 'فرع الجملة',
            'account_id'     => $this->inventoryAccount->id,
            'is_active'      => true,
            'wholesale_only' => true,
        ]);

        $this->retailStore = Store::create([
            'name'       => 'فرع القطعة',
            'account_id' => $this->inventoryAccount->id,
            'is_active'  => true,
        ]);

        $category = Category::create([
            'name' => 'مشروبات',
            'path' => '1',
        ]);

        $this->pieceUnit = Unit::create(['name' => 'قطعة']);
        $this->cartonUnit = Unit::create(['name' => 'كرتونة']);

        $this->item = Item::create([
            'category_id'   => $category->id,
            'category_path' => '1',
            'name'          => 'عصير برتقال',
            'item_type'     => 'product',
            'base_unit_id'  => $this->pieceUnit->id,
            'is_active'     => true,
            'is_composite'  => false,
            'track_batches' => false,
        ]);

        $this->pieceItemUnit = ItemUnit::create([
            'item_id'           => $this->item->id,
            'unit_id'           => $this->pieceUnit->id,
            'conversion_factor' => 1,
            'cost'              => 10,
            'price'             => 15,
        ]);

        $this->cartonItemUnit = ItemUnit::create([
            'item_id'           => $this->item->id,
            'unit_id'           => $this->cartonUnit->id,
            'conversion_factor' => 12,
            'cost'              => 120,
            'price'             => 160,
        ]);

        $this->customer = Customer::factory()->create();
        $this->supplier = Supplier::factory()->create();
        $this->treasury = Treasury::factory()->create(['is_active' => true]);
        $this->bank = Bank::factory()->create(['is_active' => true]);

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('Super Admin');

        Setting::updateOrCreate(
            ['key' => 'inventory_enable_batches'],
            ['value' => false, 'group' => 'inventory', 'type' => 'boolean', 'label' => 'Batches']
        );

        Sanctum::actingAs($this->superAdmin);
    }

    public function test_largest_unit_default_is_optional_and_does_not_restrict_base_unit(): void
    {
        // المخازن القائمة لا تتغير، ومخازن الجملة تعمل بأكبر وحدة تلقائياً
        $this->assertFalse($this->retailStore->fresh()->prefersLargestUnit());
        $this->assertTrue($this->wholesaleStore->fresh()->prefersLargestUnit());

        $storeId = $this->postJson('/api/stores', [
            'name'                    => 'المخزن الرئيسي',
            'default_to_largest_unit' => true,
        ])->assertCreated()
            ->assertJsonPath('data.default_to_largest_unit', true)
            ->assertJsonPath('data.wholesale_only', false)
            ->json('data.id');

        $lookup = collect($this->getJson('/api/lookups/stores')->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($lookup[$storeId]['default_to_largest_unit']);
        $this->assertFalse($lookup[$this->retailStore->id]['default_to_largest_unit']);

        $this->getJson('/api/items/' . $this->item->id . '?store_id=' . $storeId)
            ->assertOk()
            ->assertJsonPath('data.store_default_to_largest_unit', true)
            ->assertJsonPath('data.store_wholesale_only', false);

        // الخيار اقتراح فقط: الحبة تبقى مقبولة في هذا المخزن
        $this->postJson('/api/opening-stocks/draft-items', [
            'store_id' => $storeId,
            'item_id'  => $this->item->id,
            'mode'     => 'replace',
            'lines'    => [['item_unit_id' => $this->pieceItemUnit->id, 'quantity' => 5, 'unit_cost' => 10]],
        ])->assertSuccessful();

        // تعديل لا يرسل الحقل (واجهة قديمة) لا يغيّر قيمته
        $this->putJson('/api/stores/' . $storeId, ['name' => 'الرئيسي'])->assertOk()
            ->assertJsonPath('data.default_to_largest_unit', true);
        $this->putJson('/api/stores/' . $storeId, ['name' => 'الرئيسي', 'default_to_largest_unit' => false])->assertOk()
            ->assertJsonPath('data.default_to_largest_unit', false);
    }

    public function test_default_store_remains_non_wholesale_for_existing_clients(): void
    {
        $this->assertFalse($this->retailStore->fresh()->wholesale_only);

        $this->postJson('/api/purchases', [
            'invoice_type' => 'purchase',
            'store_id'     => $this->retailStore->id,
            'treasury_id'  => $this->treasury->id,
            'supplier_id'  => $this->supplier->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 100,
            'grand_total'  => 100,
            'items'        => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->pieceItemUnit->id,
                    'quantity'     => 10,
                    'unit_cost'    => 10,
                    'subtotal'     => 100,
                    'grand_total'  => 100,
                ],
            ],
        ])->assertCreated();

        $this->postJson('/api/sales', [
            'invoice_type' => 'sale',
            'store_id'     => $this->retailStore->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $this->customer->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 45,
            'grand_total'  => 45,
            'items'        => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->pieceItemUnit->id,
                    'quantity'     => 3,
                    'unit_price'   => 15,
                    'subtotal'     => 45,
                    'grand_total'  => 45,
                ],
            ],
        ])->assertCreated();

        $this->assertSame(
            7.0,
            (float) ItemStock::where('store_id', $this->retailStore->id)->where('item_id', $this->item->id)->value('current_quantity')
        );
    }

    public function test_full_wholesale_and_retail_lifecycle_and_constraints(): void
    {
        // 1. منع الشراء بالقطعة في مخزن الجملة
        $this->postJson('/api/purchases', [
            'invoice_type' => 'purchase',
            'store_id'     => $this->wholesaleStore->id,
            'treasury_id'  => $this->treasury->id,
            'supplier_id'  => $this->supplier->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 50,
            'grand_total'  => 50,
            'items'        => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->pieceItemUnit->id,
                    'quantity'     => 5,
                    'unit_cost'    => 10,
                    'subtotal'     => 50,
                    'grand_total'  => 50,
                ],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.item_unit_id']);

        // 2. شراء 100 كرتونة لفرع الجملة = 1200 قطعة داخلياً
        $this->postJson('/api/purchases', [
            'invoice_type' => 'purchase',
            'store_id'     => $this->wholesaleStore->id,
            'treasury_id'  => $this->treasury->id,
            'supplier_id'  => $this->supplier->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 12000,
            'grand_total'  => 12000,
            'items'        => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->cartonItemUnit->id,
                    'quantity'     => 100,
                    'unit_cost'    => 120,
                    'subtotal'     => 12000,
                    'grand_total'  => 12000,
                ],
            ],
        ])->assertCreated();

        // 3. منع البيع بالقطعة في مخزن الجملة
        $this->postJson('/api/sales', [
            'invoice_type' => 'sale',
            'store_id'     => $this->wholesaleStore->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $this->customer->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 15,
            'grand_total'  => 15,
            'items'        => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->pieceItemUnit->id,
                    'quantity'     => 1,
                    'unit_price'   => 15,
                    'subtotal'     => 15,
                    'grand_total'  => 15,
                ],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.item_unit_id']);

        // 4. بيع 10 كرتونة مع خصم فاتورة (سيناريو قطعة مكسورة)
        $this->postJson('/api/sales', [
            'invoice_type'    => 'sale',
            'store_id'        => $this->wholesaleStore->id,
            'treasury_id'     => $this->treasury->id,
            'customer_id'     => $this->customer->id,
            'invoice_date'    => now()->toDateString(),
            'payment_type'    => 'cash',
            'subtotal'        => 1600,
            'discount_amount' => 15,
            'grand_total'     => 1585,
            'items'           => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->cartonItemUnit->id,
                    'quantity'     => 10,
                    'unit_price'   => 160,
                    'subtotal'     => 1600,
                    'grand_total'  => 1600,
                ],
            ],
        ])->assertCreated();

        // 5. تحويل 5 كرتونة من الجملة للقطعة
        $this->postJson('/api/stock-transfers', [
            'transfer_date' => now()->toDateString(),
            'from_store_id' => $this->wholesaleStore->id,
            'to_store_id'   => $this->retailStore->id,
            'status'        => 'confirmed',
            'items'         => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->cartonItemUnit->id,
                    'quantity'     => 5,
                ],
            ],
        ])->assertCreated();

        // 6. بيع 3 قطع في فرع القطعة (المتبقي: 57 قطعة في القطعة، 85 كرتونة في الجملة)
        $this->postJson('/api/sales', [
            'invoice_type' => 'sale',
            'store_id'     => $this->retailStore->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $this->customer->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 45,
            'grand_total'  => 45,
            'items'        => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->pieceItemUnit->id,
                    'quantity'     => 3,
                    'unit_price'   => 15,
                    'subtotal'     => 45,
                    'grand_total'  => 45,
                ],
            ],
        ])->assertCreated();

        // 7. منع تحويل 7 قطع (كسر كرتونة) من فرع القطعة إلى فرع الجملة
        $this->postJson('/api/stock-transfers', [
            'transfer_date' => now()->toDateString(),
            'from_store_id' => $this->retailStore->id,
            'to_store_id'   => $this->wholesaleStore->id,
            'status'        => 'confirmed',
            'items'         => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->pieceItemUnit->id,
                    'quantity'     => 7,
                ],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.quantity']);

        // 8. السماح بتحويل 12 قطعة (كرتونة كاملة) من فرع القطعة إلى فرع الجملة -> الجملة = 86 كرتونة
        $this->postJson('/api/stock-transfers', [
            'transfer_date' => now()->toDateString(),
            'from_store_id' => $this->retailStore->id,
            'to_store_id'   => $this->wholesaleStore->id,
            'status'        => 'confirmed',
            'items'         => [
                [
                    'item_id'      => $this->item->id,
                    'item_unit_id' => $this->pieceItemUnit->id,
                    'quantity'     => 12,
                ],
            ],
        ])->assertCreated();

        // 9. التحقق من تقرير المخزون الحالي (جملة وحده ثم مختلط)
        $wholesaleReport = $this->getJson('/api/reports/inventory/current-stock?store_id=' . $this->wholesaleStore->id)
            ->assertOk();
        $wholesaleReport->assertJsonPath('summary.quantity_mode', 'wholesale')
            ->assertJsonPath('summary.display_grand_total_quantity', 86)
            ->assertJsonPath('data.0.store_wholesale_only', true)
            ->assertJsonPath('data.0.display_quantity', 86)
            ->assertJsonPath('data.0.display_unit_name', 'كرتونة')
            ->assertJsonPath('data.0.display_label', '86 كرتونة');

        $mixedReport = $this->getJson('/api/reports/inventory/current-stock')
            ->assertOk();
        $mixedReport->assertJsonPath('summary.quantity_mode', 'mixed')
            ->assertJsonPath('summary.grand_total_quantity', 1077); // 1032 + 45

        // 10. منع تحويل فرع القطعة إلى جملة فقط لوجود كسر (45 قطعة = 3 كرتونة و 9 قطعة)
        $this->putJson('/api/stores/' . $this->retailStore->id, [
            'name'           => $this->retailStore->name,
            'wholesale_only' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors(['wholesale_only']);

        // 11. تحويل حد الطلب على مخزن الجملة (10 كراتين -> 120 قطعة داخلياً)
        $this->putJson('/api/items/' . $this->item->id . '/reorder-level', [
            'store_id'      => $this->wholesaleStore->id,
            'reorder_level' => 10,
        ])->assertOk();

        $this->assertSame(
            120.0,
            (float) ItemStock::where('store_id', $this->wholesaleStore->id)->where('item_id', $this->item->id)->value('reorder_level')
        );

        $itemLookup = $this->getJson('/api/items/' . $this->item->id . '?store_id=' . $this->wholesaleStore->id)
            ->assertOk();
        $itemLookup->assertJsonPath('data.store_wholesale_only', true)
            ->assertJsonPath('data.display_reorder_level', 10)
            ->assertJsonPath('data.display_stock', 86)
            ->assertJsonPath('data.display_unit_name', 'كرتونة');

        // 12. منع اعتماد مسودة فاتورة بالقطعة عبر SaleService مباشرة (تجاوز FormRequest)
        $draftSale = Sale::create([
            'invoice_type' => 'sale',
            'status'       => Sale::STATUS_DRAFT,
            'store_id'     => $this->wholesaleStore->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->superAdmin->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 15,
            'grand_total'  => 15,
        ]);
        $draftSale->items()->create([
            'item_id'      => $this->item->id,
            'item_unit_id' => $this->pieceItemUnit->id,
            'quantity'     => 1,
            'unit_price'   => 15,
            'subtotal'     => 15,
            'grand_total'  => 15,
        ]);

        $this->expectException(ValidationException::class);
        app(SaleService::class)->confirmSale($draftSale, $this->superAdmin->id);
    }

    public function test_single_unit_and_service_items_work_in_wholesale_store(): void
    {
        $serviceItem = Item::create([
            'name'          => 'خدمة توصيل',
            'item_type'     => 'service',
            'base_unit_id'  => $this->pieceUnit->id,
            'is_active'     => true,
            'is_composite'  => false,
            'track_batches' => false,
        ]);
        $serviceUnit = ItemUnit::create([
            'item_id'           => $serviceItem->id,
            'unit_id'           => $this->pieceUnit->id,
            'conversion_factor' => 1,
            'cost'              => 0,
            'price'             => 20,
        ]);

        $this->postJson('/api/sales', [
            'invoice_type' => 'sale',
            'store_id'     => $this->wholesaleStore->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $this->customer->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 20,
            'grand_total'  => 20,
            'items'        => [
                [
                    'item_id'      => $serviceItem->id,
                    'item_unit_id' => $serviceUnit->id,
                    'quantity'     => 1,
                    'unit_price'   => 20,
                    'subtotal'     => 20,
                    'grand_total'  => 20,
                ],
            ],
        ])->assertCreated();
    }

    public function test_three_unit_item_allows_dozen_and_carton_but_blocks_piece_in_wholesale_store(): void
    {
        $dozenUnit = Unit::create(['name' => 'دستة']);

        $plasticItem = Item::create([
            'name'          => 'كورا صغيرة بغطا',
            'item_type'     => 'product',
            'base_unit_id'  => $this->pieceUnit->id,
            'is_active'     => true,
            'is_composite'  => false,
            'track_batches' => false,
        ]);

        $habbaItemUnit = ItemUnit::create([
            'item_id'           => $plasticItem->id,
            'unit_id'           => $this->pieceUnit->id,
            'conversion_factor' => 1,
            'cost'              => 4000,
            'price'             => 5000,
        ]);
        $dozenItemUnit = ItemUnit::create([
            'item_id'           => $plasticItem->id,
            'unit_id'           => $dozenUnit->id,
            'conversion_factor' => 12,
            'cost'              => 48000,
            'price'             => 60000,
        ]);
        $bigCartonUnit = ItemUnit::create([
            'item_id'           => $plasticItem->id,
            'unit_id'           => $this->cartonUnit->id,
            'conversion_factor' => 72,
            'cost'              => 288000,
            'price'             => 360000,
        ]);

        // منع الشراء بالحبة داخل مخزن الجملة
        $this->postJson('/api/purchases', [
            'invoice_type' => 'purchase',
            'store_id'     => $this->wholesaleStore->id,
            'treasury_id'  => $this->treasury->id,
            'supplier_id'  => $this->supplier->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 4000,
            'grand_total'  => 4000,
            'items'        => [
                [
                    'item_id'      => $plasticItem->id,
                    'item_unit_id' => $habbaItemUnit->id,
                    'quantity'     => 1,
                    'unit_cost'    => 4000,
                    'subtotal'     => 4000,
                    'grand_total'  => 4000,
                ],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.item_unit_id']);

        // قبول شراء 1 كرتونة (72 حبة) في الجملة و1 كرتونة (72 حبة) في التجزئة
        $this->postJson('/api/purchases', [
            'invoice_type' => 'purchase',
            'store_id'     => $this->wholesaleStore->id,
            'treasury_id'  => $this->treasury->id,
            'supplier_id'  => $this->supplier->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 288000,
            'grand_total'  => 288000,
            'items'        => [
                [
                    'item_id'      => $plasticItem->id,
                    'item_unit_id' => $bigCartonUnit->id,
                    'quantity'     => 1,
                    'unit_cost'    => 288000,
                    'subtotal'     => 288000,
                    'grand_total'  => 288000,
                ],
            ],
        ])->assertCreated();

        $this->postJson('/api/purchases', [
            'invoice_type' => 'purchase',
            'store_id'     => $this->retailStore->id,
            'treasury_id'  => $this->treasury->id,
            'supplier_id'  => $this->supplier->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 288000,
            'grand_total'  => 288000,
            'items'        => [
                [
                    'item_id'      => $plasticItem->id,
                    'item_unit_id' => $bigCartonUnit->id,
                    'quantity'     => 1,
                    'unit_cost'    => 288000,
                    'subtotal'     => 288000,
                    'grand_total'  => 288000,
                ],
            ],
        ])->assertCreated();

        // منع البيع بالحبة وقبول البيع بالدستة في مخزن الجملة (72 - 12 = 60)
        $this->postJson('/api/sales', [
            'invoice_type' => 'sale',
            'store_id'     => $this->wholesaleStore->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $this->customer->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 5000,
            'grand_total'  => 5000,
            'items'        => [
                [
                    'item_id'      => $plasticItem->id,
                    'item_unit_id' => $habbaItemUnit->id,
                    'quantity'     => 1,
                    'unit_price'   => 5000,
                    'subtotal'     => 5000,
                    'grand_total'  => 5000,
                ],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.item_unit_id']);

        $this->postJson('/api/sales', [
            'invoice_type' => 'sale',
            'store_id'     => $this->wholesaleStore->id,
            'treasury_id'  => $this->treasury->id,
            'customer_id'  => $this->customer->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'cash',
            'subtotal'     => 60000,
            'grand_total'  => 60000,
            'items'        => [
                [
                    'item_id'      => $plasticItem->id,
                    'item_unit_id' => $dozenItemUnit->id,
                    'quantity'     => 1,
                    'unit_price'   => 60000,
                    'subtotal'     => 60000,
                    'grand_total'  => 60000,
                ],
            ],
        ])->assertCreated();

        // منع تحويل 5 حبات وقبول تحويل 2 دستة من التجزئة للجملة (60 + 24 = 84)
        $this->postJson('/api/stock-transfers', [
            'transfer_date' => now()->toDateString(),
            'from_store_id' => $this->retailStore->id,
            'to_store_id'   => $this->wholesaleStore->id,
            'status'        => 'confirmed',
            'items'         => [
                [
                    'item_id'      => $plasticItem->id,
                    'item_unit_id' => $habbaItemUnit->id,
                    'quantity'     => 5,
                ],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.quantity']);

        $this->postJson('/api/stock-transfers', [
            'transfer_date' => now()->toDateString(),
            'from_store_id' => $this->retailStore->id,
            'to_store_id'   => $this->wholesaleStore->id,
            'status'        => 'confirmed',
            'items'         => [
                [
                    'item_id'      => $plasticItem->id,
                    'item_unit_id' => $dozenItemUnit->id,
                    'quantity'     => 2,
                ],
            ],
        ])->assertCreated();

        $report = $this->getJson('/api/reports/inventory/current-stock?store_id=' . $this->wholesaleStore->id)
            ->assertOk();
        $report->assertJsonPath('data.0.store_wholesale_only', true)
            ->assertJsonPath('data.0.display_quantity', 7)
            ->assertJsonPath('data.0.display_unit_name', 'دستة')
            ->assertJsonPath('data.0.display_label', '1 كرتونة و 1 دستة')
            ->assertJsonPath('data.0.display_is_fractional', false);

        // حد الطلب بوحدة أصغر وحدة جملة مسموحة (3 دستات = 36 حبة داخلياً)
        $this->putJson('/api/items/' . $plasticItem->id . '/reorder-level', [
            'store_id'      => $this->wholesaleStore->id,
            'reorder_level' => 3,
        ])->assertOk();

        $this->assertSame(
            36.0,
            (float) ItemStock::where('store_id', $this->wholesaleStore->id)->where('item_id', $plasticItem->id)->value('reorder_level')
        );
    }
}
