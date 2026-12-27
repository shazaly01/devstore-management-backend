<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\CostCenter;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\JournalEntry;
use App\Models\OpeningStock;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\Store;
use App\Models\Unit;
use App\Models\User;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class QuickInventoryDraftTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Store $otherStore;
    private Unit $pieceUnit;
    private Unit $cartonUnit;
    private Item $product;
    private ItemUnit $productPiece;
    private ItemUnit $productCarton;
    private Item $secondProduct;
    private ItemUnit $secondProductPiece;
    private Item $serviceItem;
    private ItemUnit $serviceItemUnit;
    private User $admin;
    private User $draftClerk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            PermissionSeeder::class,
            FinancialStructureSeeder::class,
            SettingSeeder::class,
        ]);

        $this->mock(LicenseService::class, function ($mock) {
            $mock->shouldReceive('getStatus')->andReturn([
                'is_read_only' => false,
                'status'       => 'active',
                'message'      => 'active',
            ]);
            $mock->shouldReceive('ensureActiveLicense')->andReturnNull();
        });

        Setting::set('inventory_enable_batches', false);

        $inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();

        $this->store = Store::create([
            'name'            => 'المخزن الرئيسي',
            'account_id'      => $inventoryAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $this->otherStore = Store::create([
            'name'            => 'مخزن الفرع الثاني',
            'account_id'      => $inventoryAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $this->pieceUnit = Unit::create(['name' => 'حبة']);
        $this->cartonUnit = Unit::create(['name' => 'كرتون']);

        $this->product = Item::create([
            'name'         => 'صنف مخزني أ',
            'item_type'    => 'product',
            'base_unit_id' => $this->pieceUnit->id,
            'is_active'    => true,
            'is_composite' => false,
        ]);

        $this->productPiece = ItemUnit::create([
            'item_id'           => $this->product->id,
            'unit_id'           => $this->pieceUnit->id,
            'conversion_factor' => 1,
            'cost'              => 10,
            'price'             => 15,
        ]);

        $this->productCarton = ItemUnit::create([
            'item_id'           => $this->product->id,
            'unit_id'           => $this->cartonUnit->id,
            'conversion_factor' => 12,
            'cost'              => 120,
            'price'             => 180,
        ]);

        $this->secondProduct = Item::create([
            'name'         => 'صنف مخزني ب',
            'item_type'    => 'product',
            'base_unit_id' => $this->pieceUnit->id,
            'is_active'    => true,
            'is_composite' => false,
        ]);

        $this->secondProductPiece = ItemUnit::create([
            'item_id'           => $this->secondProduct->id,
            'unit_id'           => $this->pieceUnit->id,
            'conversion_factor' => 1,
            'cost'              => 20,
            'price'             => 30,
        ]);

        $this->serviceItem = Item::create([
            'name'         => 'خدمة صيانة',
            'item_type'    => 'service',
            'base_unit_id' => $this->pieceUnit->id,
            'is_active'    => true,
            'is_composite' => false,
        ]);

        $this->serviceItemUnit = ItemUnit::create([
            'item_id'           => $this->serviceItem->id,
            'unit_id'           => $this->pieceUnit->id,
            'conversion_factor' => 1,
            'cost'              => 0,
            'price'             => 50,
        ]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::where('name', 'Admin')->where('guard_name', 'api')->firstOrFail());

        $draftRole = Role::firstOrCreate(['name' => 'Quick Count Clerk', 'guard_name' => 'api']);
        $draftRole->syncPermissions([
            'item.view',
            'opening_stock.view',
            'opening_stock.draft',
            'stock_adjustment.view',
            'stock_adjustment.draft',
        ]);

        $this->draftClerk = User::factory()->create(['store_id' => $this->store->id]);
        $this->draftClerk->assignRole($draftRole);
    }

    public function test_opening_stock_draft_upsert_add_replace_and_single_journal_on_confirm(): void
    {
        Sanctum::actingAs($this->admin);

        // 1. فتح مسودة فعالة وإعادة استخدامها لنفس المخزن
        $firstRes = $this->postJson('/api/opening-stocks/active-draft', ['store_id' => $this->store->id])
            ->assertOk()
            ->assertJsonPath('data.status', 'draft');
        $draftId = $firstRes->json('data.id');

        $secondRes = $this->postJson('/api/opening-stocks/active-draft', ['store_id' => $this->store->id])
            ->assertOk();
        $this->assertEquals($draftId, $secondRes->json('data.id'));

        // 2. إدخال كمية أولى للصنف (replace)
        $this->postJson("/api/opening-stocks/{$draftId}/draft-items", [
            'item_id' => $this->product->id,
            'mode'    => 'replace',
            'lines'   => [
                ['item_unit_id' => $this->productPiece->id, 'quantity' => 5, 'unit_cost' => 10],
            ],
        ])->assertOk()
            ->assertJsonPath('data.items.0.quantity', 5);

        // 3. إضافة كمية فوق المجرود (add) => 5 + 3 = 8
        $this->postJson("/api/opening-stocks/{$draftId}/draft-items", [
            'item_id' => $this->product->id,
            'mode'    => 'add',
            'lines'   => [
                ['item_unit_id' => $this->productPiece->id, 'quantity' => 3, 'unit_cost' => 10],
            ],
        ])->assertOk()
            ->assertJsonPath('data.items.0.quantity', 8);

        // 4. إضافة صنف ثانٍ
        $this->postJson("/api/opening-stocks/{$draftId}/draft-items", [
            'item_id' => $this->secondProduct->id,
            'mode'    => 'replace',
            'lines'   => [
                ['item_unit_id' => $this->secondProductPiece->id, 'quantity' => 4, 'unit_cost' => 20],
            ],
        ])->assertOk();

        // التحقق من عدم تأثر المخزون أو القيود أثناء حالة المسودة
        $this->assertEquals(0, JournalEntry::count());
        $this->assertEquals(0, ItemStock::where('store_id', $this->store->id)->sum('current_quantity'));

        // 5. رفض الخدمة غير المخزنية
        $this->postJson("/api/opening-stocks/{$draftId}/draft-items", [
            'item_id' => $this->serviceItem->id,
            'mode'    => 'replace',
            'lines'   => [
                ['item_unit_id' => $this->serviceItemUnit->id, 'quantity' => 1, 'unit_cost' => 0],
            ],
        ])->assertStatus(422);

        // 6. اعتماد المسودة => قيد محاسبي واحد متوازن (8*10 + 4*20 = 160)
        $confirmRes = $this->postJson("/api/opening-stocks/{$draftId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        $this->assertEquals(1, JournalEntry::count());
        $this->assertNotNull($confirmRes->json('data.journal_entry_id'));
        $this->assertEquals(8.0, (float) ItemStock::where('store_id', $this->store->id)->where('item_id', $this->product->id)->value('current_quantity'));
        $this->assertEquals(4.0, (float) ItemStock::where('store_id', $this->store->id)->where('item_id', $this->secondProduct->id)->value('current_quantity'));
    }

    public function test_stock_adjustment_draft_multi_unit_moved_detection_and_zero_uncounted(): void
    {
        Sanctum::actingAs($this->admin);

        // رصيد مبدئي: product = 30, secondProduct = 10
        ItemStock::create(['item_id' => $this->product->id, 'store_id' => $this->store->id, 'current_quantity' => 30]);
        ItemStock::create(['item_id' => $this->secondProduct->id, 'store_id' => $this->store->id, 'current_quantity' => 10]);

        $draftId = $this->postJson('/api/stock-adjustments/active-draft', ['store_id' => $this->store->id])
            ->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->json('data.id');

        // عدّ متعدد الوحدات: 2 كرتون (24) + 5 حبات = 29 حبة (عجز -1 عن الدفتري 30)
        $this->postJson("/api/stock-adjustments/{$draftId}/draft-items", [
            'item_id' => $this->product->id,
            'mode'    => 'replace',
            'lines'   => [
                ['item_unit_id' => $this->productCarton->id, 'physical_quantity' => 2],
                ['item_unit_id' => $this->productPiece->id, 'physical_quantity' => 5],
            ],
        ])->assertOk()
            ->assertJsonPath('data.items.0.physical_quantity', 29)
            ->assertJsonPath('data.items.0.snapshot_book_quantity', 30);

        // محاكاة بيع 4 حبات أثناء الجرد => الرصيد الدفتري يصبح 26
        ItemStock::where('item_id', $this->product->id)
            ->where('store_id', $this->store->id)
            ->update(['current_quantity' => 26]);

        // فحص شاشة المراجعة: تكتشف الصنف المتحرك والصنف غير المجرود
        $reviewRes = $this->getJson("/api/stock-adjustments/{$draftId}/review")
            ->assertOk()
            ->assertJsonPath('data.summary.moved_items_count', 1)
            ->assertJsonPath('data.summary.uncounted_with_stock_count', 1)
            ->assertJsonPath('data.moved_items.0.delta_since_count', -4)
            ->assertJsonPath('data.moved_items.0.adjusted_physical_quantity', 25);

        $this->assertEquals(0, JournalEntry::count());

        // فلتر الأصناف المخزنية غير المجرودة في ItemController
        $itemsRes = $this->getJson("/api/items?store_id={$this->store->id}&stockable_only=1&uncounted_only=1&draft_type=stock_adjustment&draft_id={$draftId}")
            ->assertOk();
        $returnedIds = collect($itemsRes->json('data'))->pluck('id')->all();
        $this->assertContains($this->secondProduct->id, $returnedIds);
        $this->assertNotContains($this->product->id, $returnedIds);
        $this->assertNotContains($this->serviceItem->id, $returnedIds);

        // اعتماد مع adjust_by_delta (29 + (-4) = 25) + zero_uncounted (secondProduct => 0)
        $this->postJson("/api/stock-adjustments/{$draftId}/confirm", [
            'movement_resolution' => 'adjust_by_delta',
            'zero_uncounted'      => true,
        ])->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        $this->assertEquals(1, JournalEntry::count());
        $this->assertEquals(25.0, (float) ItemStock::where('store_id', $this->store->id)->where('item_id', $this->product->id)->value('current_quantity'));
        $this->assertEquals(0.0, (float) ItemStock::where('store_id', $this->store->id)->where('item_id', $this->secondProduct->id)->value('current_quantity'));
    }

    public function test_draft_clerk_cannot_confirm_or_access_other_store_draft(): void
    {
        Sanctum::actingAs($this->admin);
        $otherDraftId = $this->postJson('/api/stock-adjustments/active-draft', ['store_id' => $this->otherStore->id])
            ->assertOk()
            ->json('data.id');

        Sanctum::actingAs($this->draftClerk);

        // يستطيع فتح مسودة مخزنه وحفظ عدّ
        $ownDraftId = $this->postJson('/api/stock-adjustments/active-draft', ['store_id' => $this->store->id])
            ->assertOk()
            ->json('data.id');

        $this->postJson("/api/stock-adjustments/{$ownDraftId}/draft-items", [
            'item_id' => $this->product->id,
            'mode'    => 'replace',
            'lines'   => [['item_unit_id' => $this->productPiece->id, 'physical_quantity' => 5]],
        ])->assertOk();

        // لا يستطيع الاعتماد
        $this->postJson("/api/stock-adjustments/{$ownDraftId}/confirm")
            ->assertForbidden();

        // لا يستطيع الوصول لمسودة مخزن آخر
        $this->getJson("/api/stock-adjustments/{$otherDraftId}/review")
            ->assertForbidden();
    }

    public function test_batch_tracked_opening_stock_and_adjustment_drafts(): void
    {
        Setting::set('inventory_enable_batches', true);
        Sanctum::actingAs($this->admin);

        // 1. بضاعة أول المدة بتشغيلة جديدة
        $osDraftId = $this->postJson('/api/opening-stocks/active-draft', ['store_id' => $this->store->id])
            ->assertOk()
            ->json('data.id');

        $this->postJson("/api/opening-stocks/{$osDraftId}/draft-items", [
            'item_id' => $this->product->id,
            'mode'    => 'replace',
            'lines'   => [
                [
                    'item_unit_id' => $this->productPiece->id,
                    'quantity'     => 20,
                    'unit_cost'    => 10,
                    'batch_number' => 'b-100',
                    'expiry_date'  => now()->addMonths(6)->format('Y-m-d'),
                ],
            ],
        ])->assertOk();

        $this->assertEquals(0, ItemBatch::count());

        $this->postJson("/api/opening-stocks/{$osDraftId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        $batch = ItemBatch::where('item_id', $this->product->id)->where('store_id', $this->store->id)->firstOrFail();
        $this->assertEquals(20.0, (float) $batch->current_quantity);

        // 2. تسوية جردية لنفس التشغيلة
        $adjDraftId = $this->postJson('/api/stock-adjustments/active-draft', ['store_id' => $this->store->id])
            ->assertOk()
            ->json('data.id');

        $this->postJson("/api/stock-adjustments/{$adjDraftId}/draft-items", [
            'item_id' => $this->product->id,
            'mode'    => 'replace',
            'lines'   => [
                [
                    'item_unit_id'      => $this->productPiece->id,
                    'item_batch_id'     => $batch->id,
                    'physical_quantity' => 17,
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.items.0.physical_quantity', 17)
            ->assertJsonPath('data.items.0.snapshot_book_quantity', 20);

        $this->postJson("/api/stock-adjustments/{$adjDraftId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed');

        $this->assertEquals(17.0, (float) $batch->refresh()->current_quantity);
        $this->assertEquals(17.0, (float) ItemStock::where('store_id', $this->store->id)->where('item_id', $this->product->id)->value('current_quantity'));
    }

    public function test_opening_stock_sums_mixed_units_into_one_base_balance(): void
    {
        Sanctum::actingAs($this->admin);
        [$item, $carton, $dozen, $piece] = $this->createThreeUnitItem(48, 12, 4800, 1200, 100);

        $draftId = $this->openDraft('opening-stocks', $this->store);
        $this->postJson("/api/opening-stocks/{$draftId}/draft-items", [
            'item_id' => $item->id,
            'mode'    => 'replace',
            'lines'   => [
                ['item_unit_id' => $carton->id, 'quantity' => 10, 'unit_cost' => 4800],
                ['item_unit_id' => $dozen->id, 'quantity' => 2, 'unit_cost' => 1200],
                ['item_unit_id' => $piece->id, 'quantity' => 5, 'unit_cost' => 100],
            ],
        ])->assertOk();

        $this->postJson("/api/opening-stocks/{$draftId}/confirm")->assertOk();

        $this->assertSame(509.0, $this->stockOf($item, $this->store));
        $this->assertEquals(1, JournalEntry::count());
    }

    public function test_opening_stock_confirm_fills_only_missing_unit_costs_in_wholesale_store(): void
    {
        Sanctum::actingAs($this->admin);
        $this->store->update(['wholesale_only' => true]);

        [$unpriced, $carton, $dozen, $piece] = $this->createThreeUnitItem(48, 12, 0, 0, 0);
        [$partlyPriced, $carton2, $dozen2, $piece2] = $this->createThreeUnitItem(48, 12, 0, 0, 90);

        $draftId = $this->openDraft('opening-stocks', $this->store);
        foreach ([[$unpriced, $carton], [$partlyPriced, $carton2]] as [$item, $unit]) {
            $this->postJson("/api/opening-stocks/{$draftId}/draft-items", [
                'item_id' => $item->id,
                'mode'    => 'replace',
                'lines'   => [['item_unit_id' => $unit->id, 'quantity' => 1, 'unit_cost' => 4800]],
            ])->assertOk();
        }

        // المسودة لا تغيّر كرت الصنف
        $this->assertEquals(0.0, $piece->refresh()->cost);

        $this->postJson("/api/opening-stocks/{$draftId}/confirm")->assertOk();

        $this->assertEquals(4800.0, $carton->refresh()->cost);
        $this->assertEquals(1200.0, $dozen->refresh()->cost);
        $this->assertEquals(100.0, $piece->refresh()->cost);

        // التكلفة القائمة لا تُمس
        $this->assertEquals(90.0, $piece2->refresh()->cost);
        $this->assertEquals(4800.0, $carton2->refresh()->cost);
        $this->assertEquals(1200.0, $dozen2->refresh()->cost);
    }

    public function test_adjustment_counted_in_cartons_leaves_no_fraction_when_book_is_not_a_multiple(): void
    {
        Sanctum::actingAs($this->admin);
        $this->setStock($this->product, $this->store, 29);

        $draftId = $this->openDraft('stock-adjustments', $this->store);
        $this->countItem($draftId, $this->product, [[$this->productCarton, 3]])
            ->assertJsonPath('data.items.0.item_unit_id', $this->productPiece->id)
            ->assertJsonPath('data.items.0.physical_quantity', 36)
            ->assertJsonPath('data.items.0.snapshot_book_quantity', 29);

        // الفائض 7 حبات × 10
        $this->getJson("/api/stock-adjustments/{$draftId}/review")
            ->assertOk()
            ->assertJsonPath('data.summary.total_surplus_value', 70);

        $this->postJson("/api/stock-adjustments/{$draftId}/confirm", ['movement_resolution' => 'adjust_by_delta'])
            ->assertOk();

        $this->assertSame(36.0, $this->stockOf($this->product, $this->store));
    }

    public function test_adjustment_applies_sales_during_count_exactly(): void
    {
        Sanctum::actingAs($this->admin);
        $this->setStock($this->product, $this->store, 36);

        $draftId = $this->openDraft('stock-adjustments', $this->store);
        $this->countItem($draftId, $this->product, [[$this->productCarton, 3]])
            ->assertJsonPath('data.items.0.item_unit_id', $this->productCarton->id);

        // بيع 5 حبات بعد العدّ
        $this->setStock($this->product, $this->store, 31);

        $this->postJson("/api/stock-adjustments/{$draftId}/confirm", ['movement_resolution' => 'adjust_by_delta'])
            ->assertOk();

        $this->assertSame(31.0, $this->stockOf($this->product, $this->store));
        $this->assertEquals(0, JournalEntry::count());
    }

    public function test_wholesale_adjustment_mixing_carton_and_dozen_is_exact(): void
    {
        Sanctum::actingAs($this->admin);
        $this->store->update(['wholesale_only' => true]);
        [$item, $carton, $dozen] = $this->createThreeUnitItem(36, 12, 360, 120, 10);
        $this->setStock($item, $this->store, 72);

        $draftId = $this->openDraft('stock-adjustments', $this->store);
        $this->countItem($draftId, $item, [[$carton, 2], [$dozen, 1]])
            ->assertJsonPath('data.items.0.item_unit_id', $dozen->id)
            ->assertJsonPath('data.items.0.physical_quantity', 7);

        $this->postJson("/api/stock-adjustments/{$draftId}/confirm", ['movement_resolution' => 'adjust_by_delta'])
            ->assertOk();

        $this->assertSame(84.0, $this->stockOf($item, $this->store));
    }

    public function test_recount_repairs_old_fractional_balance(): void
    {
        Sanctum::actingAs($this->admin);
        $this->setStock($this->product, $this->store, 35.9996);

        $draftId = $this->openDraft('stock-adjustments', $this->store);
        $this->countItem($draftId, $this->product, [[$this->productCarton, 3]]);

        $this->postJson("/api/stock-adjustments/{$draftId}/confirm", ['movement_resolution' => 'adjust_by_delta'])
            ->assertOk();

        $this->assertSame(36.0, $this->stockOf($this->product, $this->store));
    }

    public function test_directly_confirmed_adjustment_in_cartons_is_exact(): void
    {
        Sanctum::actingAs($this->admin);
        $this->setStock($this->product, $this->store, 29);

        $this->postJson('/api/stock-adjustments', [
            'store_id'        => $this->store->id,
            'adjustment_date' => now()->format('Y-m-d H:i:s'),
            'items'           => [
                [
                    'item_id'           => $this->product->id,
                    'item_unit_id'      => $this->productCarton->id,
                    'book_quantity'     => 2.4167,
                    'physical_quantity' => 3,
                    'unit_cost'         => 120,
                ],
            ],
        ])->assertCreated();

        $this->assertSame(36.0, $this->stockOf($this->product, $this->store));
    }

    public function test_new_batch_in_adjustment_is_not_inflated_by_total_item_stock(): void
    {
        Setting::set('inventory_enable_batches', true);
        Sanctum::actingAs($this->admin);

        $expiry = now()->addMonths(6)->format('Y-m-d');
        ItemBatch::create([
            'item_id'          => $this->product->id,
            'store_id'         => $this->store->id,
            'batch_number'     => 'OLD-1',
            'expiry_date'      => $expiry,
            'unit_cost'        => 10,
            'current_quantity' => 20,
            'is_active'        => true,
        ]);
        $this->setStock($this->product, $this->store, 20);

        $draftId = $this->openDraft('stock-adjustments', $this->store);
        $this->postJson("/api/stock-adjustments/{$draftId}/draft-items", [
            'item_id' => $this->product->id,
            'mode'    => 'replace',
            'lines'   => [
                [
                    'item_unit_id'      => $this->productPiece->id,
                    'physical_quantity' => 5,
                    'unit_cost'         => 10,
                    'batch_number'      => 'NEW-1',
                    'expiry_date'       => $expiry,
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.items.0.live_book_quantity', 0)
            ->assertJsonPath('data.items.0.stock_changed_since_count', false);

        $this->getJson("/api/stock-adjustments/{$draftId}/review")
            ->assertOk()
            ->assertJsonPath('data.summary.moved_items_count', 0);

        $this->postJson("/api/stock-adjustments/{$draftId}/confirm", ['movement_resolution' => 'adjust_by_delta'])
            ->assertOk();

        $batchQty = fn (string $number) => (float) ItemBatch::where('item_id', $this->product->id)
            ->where('batch_number', $number)
            ->value('current_quantity');

        $this->assertSame(5.0, $batchQty('NEW-1'));
        $this->assertSame(20.0, $batchQty('OLD-1'));
        $this->assertSame(25.0, $this->stockOf($this->product, $this->store));
    }

    public function test_opening_and_adjustment_journals_carry_store_cost_center(): void
    {
        Sanctum::actingAs($this->admin);
        $center = CostCenter::create(['code' => 'MAIN', 'name' => 'المخزن الرئيسي', 'is_active' => true]);
        $this->store->update(['cost_center_id' => $center->id]);

        $centersOf = fn (int $entryId) => JournalEntry::with('lines')->findOrFail($entryId)
            ->lines->pluck('cost_center_id')->all();

        $openStock = function (Store $store): int {
            $draftId = $this->openDraft('opening-stocks', $store);
            $this->postJson("/api/opening-stocks/{$draftId}/draft-items", [
                'item_id' => $this->product->id,
                'mode'    => 'replace',
                'lines'   => [['item_unit_id' => $this->productCarton->id, 'quantity' => 2, 'unit_cost' => 120]],
            ])->assertOk();

            return (int) $this->postJson("/api/opening-stocks/{$draftId}/confirm")
                ->assertOk()
                ->json('data.journal_entry_id');
        };

        $adjustStock = function (Store $store, int $pieces): int {
            $draftId = $this->openDraft('stock-adjustments', $store);
            $this->countItem($draftId, $this->product, [[$this->productPiece, $pieces]]);

            return (int) $this->postJson("/api/stock-adjustments/{$draftId}/confirm")
                ->assertOk()
                ->json('data.journal_entry_id');
        };

        // مخزن مرتبط بمركز: أول المدة ثم عجز ثم فائض
        $this->assertSame([$center->id, $center->id], $centersOf($openStock($this->store)));
        $this->assertSame([$center->id, $center->id], $centersOf($adjustStock($this->store, 22)));
        $this->assertSame([$center->id, $center->id], $centersOf($adjustStock($this->store, 25)));

        // مخزن بدون مركز يبقى سلوكه كما هو
        $this->assertSame([null, null], $centersOf($openStock($this->otherStore)));
        $this->assertSame([null, null], $centersOf($adjustStock($this->otherStore, 22)));
    }

    public function test_material_consumption_journal_carries_store_cost_center(): void
    {
        Sanctum::actingAs($this->admin);
        $center = CostCenter::create(['code' => 'MAIN', 'name' => 'المخزن الرئيسي', 'is_active' => true]);
        $this->store->update(['cost_center_id' => $center->id]);

        foreach ([[$this->store, $center->id], [$this->otherStore, null]] as [$store, $expectedCenterId]) {
            $this->setStock($this->product, $store, 10);

            $entryId = $this->postJson('/api/material-consumptions', [
                'store_id'     => $store->id,
                'item_id'      => $this->product->id,
                'item_unit_id' => $this->productPiece->id,
                'quantity'     => 2,
            ])->assertCreated()->json('data.journal_entry_id');

            $lines = JournalEntry::with('lines')->findOrFail($entryId)->lines;

            $this->assertSame([$expectedCenterId, $expectedCenterId], $lines->pluck('cost_center_id')->all());
            $this->assertEquals(20.0, (float) $lines->sum('debit'));
            $this->assertSame(8.0, $this->stockOf($this->product, $store));
        }
    }

    public function test_draft_opens_with_first_item_only_and_is_not_reopened_after_confirm(): void
    {
        Sanctum::actingAs($this->admin);

        foreach ($this->quickCountResources() as $resource => [$model, $dateColumn, $quantityKey]) {
            // الدخول لوضع الجرد قراءة فقط ولا ينشئ مستنداً
            $this->travelTo('2026-12-22 10:00:00');
            $this->assertNull($this->currentDraftId($resource, $this->store));
            $this->assertSame(0, $model::withTrashed()->count());

            // المسودة تُفتح مع أول صنف وبتاريخ حفظه
            $this->travelTo('2026-12-27 10:00:00');
            $draftId = $this->saveFirstItem($resource, $this->store, $this->product, $this->productPiece, $quantityKey, 5)
                ->assertOk()
                ->assertJsonPath('data.status', 'draft')
                ->assertJsonCount(1, 'data.items')
                ->json('data.id');
            $this->assertSame('2026-12-27', $model::findOrFail($draftId)->{$dateColumn}->toDateString());

            // الصنف الثاني يدخل في نفس المسودة، ومخزن آخر لا يراها
            $this->saveFirstItem($resource, $this->store, $this->secondProduct, $this->secondProductPiece, $quantityKey, 3)
                ->assertOk()
                ->assertJsonPath('data.id', $draftId)
                ->assertJsonCount(2, 'data.items');
            $this->assertSame($draftId, $this->currentDraftId($resource, $this->store));
            $this->assertNull($this->currentDraftId($resource, $this->otherStore));

            // بعد الاعتماد يبقى المستند المعتمد وحده دون مسودة جديدة
            $this->postJson("/api/{$resource}/{$draftId}/confirm")
                ->assertOk()
                ->assertJsonPath('data.status', 'confirmed');
            $this->assertNull($this->currentDraftId($resource, $this->store));
            $this->assertSame(1, $model::withTrashed()->count());
        }
    }

    public function test_failed_first_item_leaves_no_empty_draft(): void
    {
        Sanctum::actingAs($this->admin);

        foreach ($this->quickCountResources() as $resource => [$model, , $quantityKey]) {
            $this->saveFirstItem($resource, $this->store, $this->serviceItem, $this->serviceItemUnit, $quantityKey, 5)
                ->assertStatus(422);

            $this->assertSame(0, $model::withTrashed()->count());
        }
    }

    public function test_removing_last_item_cancels_the_draft(): void
    {
        Sanctum::actingAs($this->admin);

        foreach ($this->quickCountResources() as $resource => [$model, , $quantityKey]) {
            $this->saveFirstItem($resource, $this->store, $this->product, $this->productPiece, $quantityKey, 5)->assertOk();
            $draft = $this->saveFirstItem($resource, $this->store, $this->secondProduct, $this->secondProductPiece, $quantityKey, 3)
                ->assertOk()
                ->json('data');
            [$firstLineId, $secondLineId] = array_column($draft['items'], 'id');

            $this->deleteJson("/api/{$resource}/{$draft['id']}/draft-items/{$firstLineId}")
                ->assertOk()
                ->assertJsonPath('data.id', $draft['id'])
                ->assertJsonCount(1, 'data.items');

            $this->deleteJson("/api/{$resource}/{$draft['id']}/draft-items/{$secondLineId}")
                ->assertOk()
                ->assertJsonPath('data', null);

            $this->assertSoftDeleted($model::withTrashed()->findOrFail($draft['id']));
            $this->assertNull($this->currentDraftId($resource, $this->store));
        }
    }

    public function test_old_empty_draft_is_ignored_when_counting_starts(): void
    {
        Sanctum::actingAs($this->admin);

        foreach ($this->quickCountResources() as $resource => [, , $quantityKey]) {
            $emptyDraftId = $this->openDraft($resource, $this->store);
            $this->assertNull($this->currentDraftId($resource, $this->store));

            $newDraftId = $this->saveFirstItem($resource, $this->store, $this->product, $this->productPiece, $quantityKey, 5)
                ->assertOk()
                ->json('data.id');

            $this->assertNotSame($emptyDraftId, $newDraftId);
            $this->assertSame($newDraftId, $this->currentDraftId($resource, $this->store));
        }
    }

    public function test_store_clerk_first_item_is_forced_to_own_store_and_requires_permission(): void
    {
        foreach ($this->quickCountResources() as $resource => [$model, , $quantityKey]) {
            Sanctum::actingAs($this->admin);
            $this->saveFirstItem($resource, $this->otherStore, $this->product, $this->productPiece, $quantityKey, 7)->assertOk();

            // يطلب مخزناً آخر فيُجبر على مخزنه في القراءة والحفظ
            Sanctum::actingAs($this->draftClerk);
            $this->assertNull($this->currentDraftId($resource, $this->otherStore));
            $ownDraftId = $this->saveFirstItem($resource, $this->otherStore, $this->product, $this->productPiece, $quantityKey, 5)
                ->assertOk()
                ->json('data.id');
            $this->assertSame($this->store->id, (int) $model::findOrFail($ownDraftId)->store_id);

            Sanctum::actingAs(User::factory()->create());
            $this->getJson("/api/{$resource}/active-draft?store_id={$this->store->id}")->assertForbidden();
            $this->saveFirstItem($resource, $this->store, $this->product, $this->productPiece, $quantityKey, 5)->assertForbidden();
        }
    }

    public function test_saving_into_draft_confirmed_by_another_user_does_not_open_a_new_one(): void
    {
        foreach ($this->quickCountResources() as $resource => [$model, , $quantityKey]) {
            Sanctum::actingAs($this->draftClerk);
            $draftId = $this->saveFirstItem($resource, $this->store, $this->product, $this->productPiece, $quantityKey, 5)
                ->assertOk()
                ->json('data.id');

            Sanctum::actingAs($this->admin);
            $this->postJson("/api/{$resource}/{$draftId}/confirm")->assertOk();
            $stockAfterConfirm = $this->stockOf($this->product, $this->store);

            $payload = [
                'item_id' => $this->product->id,
                'mode'    => 'replace',
                'lines'   => [[
                    'item_unit_id' => $this->productPiece->id,
                    $quantityKey   => 9,
                    'unit_cost'    => 10,
                ]],
            ];

            $this->postJson("/api/{$resource}/{$draftId}/draft-items", $payload)->assertStatus(422);
            Sanctum::actingAs($this->draftClerk);
            $this->postJson("/api/{$resource}/{$draftId}/draft-items", $payload)->assertForbidden();

            $this->assertSame(1, $model::withTrashed()->count());
            $this->assertSame($stockAfterConfirm, $this->stockOf($this->product, $this->store));
        }
    }

    /**
     * @return array<string, array{0: class-string, 1: string, 2: string}> المسار => [الموديل، عمود التاريخ، حقل الكمية]
     */
    private function quickCountResources(): array
    {
        return [
            'opening-stocks'    => [OpeningStock::class, 'opening_date', 'quantity'],
            'stock-adjustments' => [StockAdjustment::class, 'adjustment_date', 'physical_quantity'],
        ];
    }

    private function currentDraftId(string $resource, Store $store): ?int
    {
        return $this->getJson("/api/{$resource}/active-draft?store_id={$store->id}")
            ->assertOk()
            ->json('data.id');
    }

    private function saveFirstItem(
        string $resource,
        Store $store,
        Item $item,
        ItemUnit $unit,
        string $quantityKey,
        float $quantity
    ): \Illuminate\Testing\TestResponse {
        return $this->postJson("/api/{$resource}/draft-items", [
            'store_id' => $store->id,
            'item_id'  => $item->id,
            'mode'     => 'replace',
            'lines'    => [[
                'item_unit_id' => $unit->id,
                $quantityKey   => $quantity,
                'unit_cost'    => (float) $unit->cost,
            ]],
        ]);
    }

    /**
     * @return array{0: Item, 1: ItemUnit, 2: ItemUnit, 3: ItemUnit} الصنف ثم الكرتونة ثم الدستة ثم الحبة
     */
    private function createThreeUnitItem(
        float $cartonFactor,
        float $dozenFactor,
        float $cartonCost,
        float $dozenCost,
        float $pieceCost
    ): array {
        $dozenUnit = Unit::firstOrCreate(['name' => 'دستة']);
        $item = Item::create([
            'name'         => 'صنف ثلاثي الوحدات ' . (Item::count() + 1),
            'item_type'    => 'product',
            'base_unit_id' => $this->pieceUnit->id,
            'is_active'    => true,
            'is_composite' => false,
        ]);

        $createUnit = fn (Unit $unit, float $factor, float $cost) => ItemUnit::create([
            'item_id'           => $item->id,
            'unit_id'           => $unit->id,
            'conversion_factor' => $factor,
            'cost'              => $cost,
            'price'             => 0,
        ]);

        $piece = $createUnit($this->pieceUnit, 1, $pieceCost);
        $dozen = $createUnit($dozenUnit, $dozenFactor, $dozenCost);
        $carton = $createUnit($this->cartonUnit, $cartonFactor, $cartonCost);

        return [$item, $carton, $dozen, $piece];
    }

    private function openDraft(string $resource, Store $store): int
    {
        return (int) $this->postJson("/api/{$resource}/active-draft", ['store_id' => $store->id])
            ->assertOk()
            ->json('data.id');
    }

    /**
     * @param  array<int, array{0: ItemUnit, 1: float|int}>  $counts
     */
    private function countItem(int $draftId, Item $item, array $counts): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/stock-adjustments/{$draftId}/draft-items", [
            'item_id' => $item->id,
            'mode'    => 'replace',
            'lines'   => array_map(fn (array $count) => [
                'item_unit_id'      => $count[0]->id,
                'physical_quantity' => $count[1],
                'unit_cost'         => $count[0]->cost,
            ], $counts),
        ])->assertOk();
    }

    private function setStock(Item $item, Store $store, float $quantity): void
    {
        ItemStock::updateOrCreate(
            ['item_id' => $item->id, 'store_id' => $store->id],
            ['current_quantity' => $quantity]
        );
    }

    private function stockOf(Item $item, Store $store): float
    {
        return (float) ItemStock::where('store_id', $store->id)
            ->where('item_id', $item->id)
            ->value('current_quantity');
    }
}
