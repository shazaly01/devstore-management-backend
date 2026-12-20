<?php

namespace Tests\Feature;

use App\Models\Account;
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
}
