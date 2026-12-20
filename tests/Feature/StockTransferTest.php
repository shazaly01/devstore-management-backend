<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\CostCenter;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemMovement;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\JournalEntry;
use App\Models\Setting;
use App\Models\StockTransfer;
use App\Models\StockTransferItemBatch;
use App\Models\Store;
use App\Models\Unit;
use App\Models\User;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StockTransferTest extends TestCase
{
    use RefreshDatabase;

    private Account $inventoryAccount;
    private Store $storeA;
    private Store $storeB;
    private Store $storeC;
    private Unit $pieceUnit;
    private Unit $boxUnit;
    private Category $category;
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

        $this->storeA = Store::create([
            'name'       => 'المخزن الرئيسي',
            'account_id' => $this->inventoryAccount->id,
            'is_active'  => true,
        ]);

        $this->storeB = Store::create([
            'name'       => 'مخزن الفرع الأول',
            'account_id' => $this->inventoryAccount->id,
            'is_active'  => true,
        ]);

        $this->storeC = Store::create([
            'name'       => 'مخزن الإتلاف والمرتجعات',
            'account_id' => $this->inventoryAccount->id,
            'is_active'  => true,
        ]);

        $this->category = Category::create([
            'name' => 'أدوية ومستلزمات',
            'path' => '1',
        ]);

        $this->pieceUnit = Unit::create(['name' => 'قطعة']);
        $this->boxUnit   = Unit::create(['name' => 'علبة']);

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('Super Admin');

        Setting::updateOrCreate(
            ['key' => 'inventory_enable_batches'],
            ['value' => false, 'group' => 'inventory', 'type' => 'boolean', 'label' => 'Batches']
        );
        Setting::updateOrCreate(
            ['key' => 'pos_allow_negative_sale'],
            ['value' => false, 'group' => 'pos', 'type' => 'boolean', 'label' => 'Negative Sale']
        );
    }

    /**
     * @return array{item: Item, piece: ItemUnit, box: ItemUnit}
     */
    private function createProductItem(
        string $name = 'صنف تجريبي',
        float $baseCost = 10.0,
        bool $trackBatches = false,
        float $boxFactor = 12.0,
        bool $isComposite = false,
        string $itemType = 'product'
    ): array {
        $item = Item::create([
            'category_id'   => $this->category->id,
            'category_path' => (string) $this->category->id,
            'name'          => $name,
            'item_type'     => $itemType,
            'base_unit_id'  => $this->pieceUnit->id,
            'is_active'     => true,
            'is_composite'  => $isComposite,
            'track_batches' => $trackBatches,
        ]);

        $piece = ItemUnit::create([
            'item_id'           => $item->id,
            'unit_id'           => $this->pieceUnit->id,
            'conversion_factor' => 1,
            'cost'              => $baseCost,
            'price'             => $baseCost * 1.5,
        ]);

        $box = ItemUnit::create([
            'item_id'           => $item->id,
            'unit_id'           => $this->boxUnit->id,
            'conversion_factor' => $boxFactor,
            'cost'              => $baseCost * $boxFactor,
            'price'             => $baseCost * $boxFactor * 1.4,
        ]);

        return ['item' => $item, 'piece' => $piece, 'box' => $box];
    }

    private function seedStock(Item $item, Store $store, float $qty): ItemStock
    {
        return ItemStock::create([
            'item_id'          => $item->id,
            'store_id'         => $store->id,
            'current_quantity' => $qty,
        ]);
    }

    public function test_legacy_client_without_cost_centers_or_batches_can_transfer_smoothly(): void
    {
        Sanctum::actingAs($this->superAdmin, ['*']);

        $product = $this->createProductItem('صنف عادي', 25.0, false);
        $this->seedStock($product['item'], $this->storeA, 20);

        $response = $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'notes'         => 'تحويل تشغيل عادي بدون مراكز تكلفة',
            'items'         => [
                [
                    'item_id'      => $product['item']->id,
                    'item_unit_id' => $product['piece']->id,
                    'quantity'     => 8,
                ],
            ],
        ])->assertCreated();

        $transfer = StockTransfer::findOrFail($response->json('data.id'));

        $this->assertStringStartsWith('TRF-2026-', $transfer->transfer_number);
        $this->assertSame(StockTransfer::STATUS_CONFIRMED, $transfer->status);
        $this->assertNull($transfer->from_cost_center_id);
        $this->assertNull($transfer->to_cost_center_id);
        $this->assertEquals(200.00, (float) $transfer->total_cost);
        $this->assertNotNull($transfer->journal_entry_id);

        // التحقق من أرصدة المخزون في المخزنين
        $this->assertEquals(12.0, (float) ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeA->id)->value('current_quantity'));
        $this->assertEquals(8.0, (float) ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeB->id)->value('current_quantity'));

        // التحقق من حركات الصادر والوارد
        $this->assertDatabaseHas('item_movements', [
            'document_no'   => $transfer->transfer_number,
            'store_id'      => $this->storeA->id,
            'movement_type' => 'transfer_out',
            'base_quantity' => -8.0,
            'item_batch_id' => null,
        ]);
        $this->assertDatabaseHas('item_movements', [
            'document_no'   => $transfer->transfer_number,
            'store_id'      => $this->storeB->id,
            'movement_type' => 'transfer_in',
            'base_quantity' => 8.0,
            'item_batch_id' => null,
        ]);

        // التحقق من القيد المحاسبي المزدوج على حساب 1104 مع بقاء صافي الحساب صفراً
        $entry = JournalEntry::with('lines')->findOrFail($transfer->journal_entry_id);
        $this->assertCount(2, $entry->lines);

        $debitLine = $entry->lines->firstWhere('debit', '>', 0);
        $creditLine = $entry->lines->firstWhere('credit', '>', 0);

        $this->assertEquals($this->inventoryAccount->id, $debitLine->account_id);
        $this->assertEquals(Store::class, $debitLine->sub_ledger_type);
        $this->assertEquals($this->storeB->id, $debitLine->sub_ledger_id);
        $this->assertNull($debitLine->cost_center_id);
        $this->assertEquals(200.00, (float) $debitLine->debit);

        $this->assertEquals($this->inventoryAccount->id, $creditLine->account_id);
        $this->assertEquals(Store::class, $creditLine->sub_ledger_type);
        $this->assertEquals($this->storeA->id, $creditLine->sub_ledger_id);
        $this->assertNull($creditLine->cost_center_id);
        $this->assertEquals(200.00, (float) $creditLine->credit);

        $this->assertEquals(0.00, (float) $this->inventoryAccount->fresh()->current_balance);
        $this->assertSame(0, StockTransferItemBatch::count());
    }

    public function test_draft_and_confirm_workflow_respects_permissions(): void
    {
        $draftRole = Role::firstOrCreate(['name' => 'Transfer Draft Clerk', 'guard_name' => 'api']);
        $draftRole->syncPermissions(['stock_transfer.view', 'stock_transfer.draft']);
        $draftUser = User::factory()->create();
        $draftUser->assignRole($draftRole);

        $confirmRole = Role::firstOrCreate(['name' => 'Transfer Approver', 'guard_name' => 'api']);
        $confirmRole->syncPermissions(['stock_transfer.view', 'stock_transfer.confirm', 'stock_transfer.update']);
        $confirmer = User::factory()->create();
        $confirmer->assignRole($confirmRole);

        $product = $this->createProductItem('صنف مسودة', 15.0, false);
        $this->seedStock($product['item'], $this->storeA, 10);

        // موظف المسودة ممنوع من الترحيل المباشر
        Sanctum::actingAs($draftUser, ['*']);
        $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'status'        => StockTransfer::STATUS_CONFIRMED,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 3],
            ],
        ])->assertForbidden();

        // موظف المسودة ينشئ مسودة بدون أي أثر مخزني أو مالي
        $draftRes = $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'status'        => StockTransfer::STATUS_DRAFT,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 3],
            ],
        ])->assertCreated();

        $transferId = $draftRes->json('data.id');
        $transfer = StockTransfer::findOrFail($transferId);

        $this->assertTrue($transfer->isDraft());
        $this->assertNull($transfer->journal_entry_id);
        $this->assertEquals(10.0, (float) ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeA->id)->value('current_quantity'));
        $this->assertSame(0, ItemMovement::where('document_no', $transfer->transfer_number)->count());

        // موظف المسودة لا يستطيع اعتماد المسودة
        $this->postJson("/api/stock-transfers/{$transferId}/confirm")->assertForbidden();

        // المعتمد يؤكد المسودة
        Sanctum::actingAs($confirmer, ['*']);
        $this->postJson("/api/stock-transfers/{$transferId}/confirm")->assertOk();

        $transfer->refresh();
        $this->assertTrue($transfer->isConfirmed());
        $this->assertSame($confirmer->id, $transfer->confirmed_by);
        $this->assertNotNull($transfer->confirmed_at);
        $this->assertNotNull($transfer->journal_entry_id);
        $this->assertEquals(7.0, (float) ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeA->id)->value('current_quantity'));
        $this->assertEquals(3.0, (float) ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeB->id)->value('current_quantity'));

        // منع إرجاع السند المؤكد إلى مسودة
        $this->putJson("/api/stock-transfers/{$transferId}", [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'status'        => StockTransfer::STATUS_DRAFT,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 3],
            ],
        ])->assertStatus(422);
    }

    public function test_cost_centers_are_inferred_automatically_and_enforced_when_required(): void
    {
        Sanctum::actingAs($this->superAdmin, ['*']);

        $ccA = CostCenter::create(['code' => 'BR1', 'name' => 'فرع 1', 'is_active' => true]);
        $ccB = CostCenter::create(['code' => 'BR2', 'name' => 'فرع 2', 'is_active' => true]);

        // ربط المخزنين بمراكز التكلفة عبر API المخازن
        $this->putJson("/api/stores/{$this->storeA->id}", [
            'name'           => $this->storeA->name,
            'cost_center_id' => $ccA->id,
        ])->assertOk()->assertJsonPath('data.cost_center_id', $ccA->id);

        $this->putJson("/api/stores/{$this->storeB->id}", [
            'name'           => $this->storeB->name,
            'cost_center_id' => $ccB->id,
        ])->assertOk()->assertJsonPath('data.cost_center_id', $ccB->id);

        // تعديل الاسم فقط دون إرسال cost_center_id يحافظ على الربط القائم
        $this->putJson("/api/stores/{$this->storeA->id}", [
            'name' => 'المخزن الرئيسي المحدّث',
        ])->assertOk()->assertJsonPath('data.cost_center_id', $ccA->id);

        // تفعيل إلزام مركز التكلفة على حساب المخزون 1104
        $this->inventoryAccount->update(['requires_cost_center' => true]);

        $product = $this->createProductItem('صنف مراكز تكلفة', 40.0, false);
        $this->seedStock($product['item'], $this->storeA, 10);

        // التحويل إلى storeC (بدون مركز تكلفة) يُرفض برسالة واضحة
        $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeC->id,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 2],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['to_store_id']);

        // التحويل من storeA (BR1) إلى storeB (BR2) ينجح ويستنتج مركزي التكلفة تلقائياً
        $res = $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 4],
            ],
        ])->assertCreated();

        $transfer = StockTransfer::findOrFail($res->json('data.id'));
        $this->assertStringStartsWith('BR1-TRF-2026-', $transfer->transfer_number);
        $this->assertSame($ccA->id, $transfer->from_cost_center_id);
        $this->assertSame($ccB->id, $transfer->to_cost_center_id);

        $entry = JournalEntry::with('lines')->findOrFail($transfer->journal_entry_id);
        $this->assertSame($ccB->id, (int) $entry->lines->firstWhere('debit', '>', 0)->cost_center_id);
        $this->assertSame($ccA->id, (int) $entry->lines->firstWhere('credit', '>', 0)->cost_center_id);

        // منع حذف مركز تكلفة مرتبط بمخزن/تحويل
        $this->deleteJson("/api/cost-centers/{$ccA->id}")->assertStatus(422);
    }

    public function test_mixed_batch_fefo_and_non_batch_items_in_same_transfer(): void
    {
        Setting::where('key', 'inventory_enable_batches')->update(['value' => true]);
        Sanctum::actingAs($this->superAdmin, ['*']);

        // صنف بباتشات + صنف بدون باتشات
        $batchProduct = $this->createProductItem('دواء بالباتش', 10.0, true, 12.0);
        $plainProduct = $this->createProductItem('شاش بدون باتش', 5.0, false, 10.0);

        $this->seedStock($batchProduct['item'], $this->storeA, 25); // 5 منتهية + 5 قريبة + 15 بعيدة
        $this->seedStock($plainProduct['item'], $this->storeA, 20);

        $expiredBatch = ItemBatch::create([
            'item_id'          => $batchProduct['item']->id,
            'store_id'         => $this->storeA->id,
            'batch_number'     => 'EXP-01',
            'expiry_date'      => '2026-01-01',
            'current_quantity' => 5,
            'unit_cost'        => 8.0,
            'is_active'        => true,
        ]);

        $soonBatch = ItemBatch::create([
            'item_id'          => $batchProduct['item']->id,
            'store_id'         => $this->storeA->id,
            'batch_number'     => 'LOT-A',
            'expiry_date'      => '2027-03-01',
            'current_quantity' => 5,
            'unit_cost'        => 12.0,
            'is_active'        => true,
        ]);

        $laterBatch = ItemBatch::create([
            'item_id'          => $batchProduct['item']->id,
            'store_id'         => $this->storeA->id,
            'batch_number'     => 'LOT-B',
            'expiry_date'      => '2028-06-01',
            'current_quantity' => 15,
            'unit_cost'        => 20.0,
            'is_active'        => true,
        ]);

        // تحويل 1 علبة (12 قطعة) تلقائياً بنظام FEFO -> يتخطى المنتهي ويأخذ 5 من LOT-A (5*12=60) + 7 من LOT-B (7*20=140) = 200
        // + 4 قطع من الصنف العادي (4*5=20) => إجمالي القيد = 220
        $res = $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'items'         => [
                [
                    'item_id'      => $batchProduct['item']->id,
                    'item_unit_id' => $batchProduct['box']->id,
                    'quantity'     => 1,
                ],
                [
                    'item_id'      => $plainProduct['item']->id,
                    'item_unit_id' => $plainProduct['piece']->id,
                    'quantity'     => 4,
                ],
            ],
        ])->assertCreated();

        $transfer = StockTransfer::findOrFail($res->json('data.id'));
        $this->assertEquals(220.00, (float) $transfer->total_cost);

        // التأكد من بقاء المنتهي كما هو في المخزن المصدر وتوزيع FEFO الصحيح
        $this->assertEquals(5.0, (float) $expiredBatch->fresh()->current_quantity);
        $this->assertEquals(0.0, (float) $soonBatch->fresh()->current_quantity);
        $this->assertEquals(8.0, (float) $laterBatch->fresh()->current_quantity);

        $destLotA = ItemBatch::where('item_id', $batchProduct['item']->id)
            ->where('store_id', $this->storeB->id)
            ->where('batch_number', 'LOT-A')
            ->firstOrFail();
        $destLotB = ItemBatch::where('item_id', $batchProduct['item']->id)
            ->where('store_id', $this->storeB->id)
            ->where('batch_number', 'LOT-B')
            ->firstOrFail();

        $this->assertEquals(5.0, (float) $destLotA->current_quantity);
        $this->assertEquals(12.0, (float) $destLotA->unit_cost);
        $this->assertEquals(7.0, (float) $destLotB->current_quantity);
        $this->assertEquals(20.0, (float) $destLotB->unit_cost);

        // التأكد من الصنف العادي بدون باتشات
        $this->assertEquals(16.0, (float) ItemStock::where('item_id', $plainProduct['item']->id)->where('store_id', $this->storeA->id)->value('current_quantity'));
        $this->assertEquals(4.0, (float) ItemStock::where('item_id', $plainProduct['item']->id)->where('store_id', $this->storeB->id)->value('current_quantity'));
        $this->assertSame(2, StockTransferItemBatch::where('stock_transfer_id', $transfer->id)->count());

        // إتاحة التحويل اليدوي لتشغيلة منتهية الصلاحية وموقوفة نحو مخزن الإتلاف
        $expiredBatch->update(['is_active' => false]);
        $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeC->id,
            'items'         => [
                [
                    'item_id'       => $batchProduct['item']->id,
                    'item_unit_id'  => $batchProduct['piece']->id,
                    'item_batch_id' => $expiredBatch->id,
                    'quantity'      => 5,
                ],
            ],
        ])->assertCreated();

        $destExpired = ItemBatch::where('item_id', $batchProduct['item']->id)
            ->where('store_id', $this->storeC->id)
            ->where('batch_number', 'EXP-01')
            ->firstOrFail();
        $this->assertEquals(5.0, (float) $destExpired->current_quantity);
        $this->assertFalse((bool) $destExpired->is_active);
    }

    public function test_negative_stock_and_invalid_items_and_reversal_guards(): void
    {
        Setting::where('key', 'pos_allow_negative_sale')->update(['value' => true]);
        Sanctum::actingAs($this->superAdmin, ['*']);

        $product = $this->createProductItem('صنف محمي', 10.0, false);
        $service = $this->createProductItem('خدمة توصيل', 5.0, false, 1.0, false, 'service');
        $composite = $this->createProductItem('وجبة مجمعة', 20.0, false, 1.0, true, 'product');

        $this->seedStock($product['item'], $this->storeA, 5);

        // منع التحويل بالسالب حتى مع تفعيل البيع بالسالب في الكاشير
        $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 6],
            ],
        ])->assertStatus(422);

        // منع تحويل الخدمة أو الصنف المركب أو لنفس المخزن
        $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'items'         => [
                ['item_id' => $service['item']->id, 'item_unit_id' => $service['piece']->id, 'quantity' => 1],
            ],
        ])->assertStatus(422);

        $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'items'         => [
                ['item_id' => $composite['item']->id, 'item_unit_id' => $composite['piece']->id, 'quantity' => 1],
            ],
        ])->assertStatus(422);

        $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeA->id,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 1],
            ],
        ])->assertStatus(422);

        // إنشاء تحويل صحيح ثم استهلاك جزء منه في المخزن المستلم -> يجب منع الحذف
        $res = $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 5],
            ],
        ])->assertCreated();

        $transferId = $res->json('data.id');
        ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeB->id)->update(['current_quantity' => 3]);

        $this->deleteJson("/api/stock-transfers/{$transferId}")->assertStatus(422);

        // إعادة الرصيد إلى 5 -> ينجح التعديل إلى 3 ثم الحذف الكامل وعكس القيد والحركات
        ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeB->id)->update(['current_quantity' => 5]);

        $this->putJson("/api/stock-transfers/{$transferId}", [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 3],
            ],
        ])->assertOk()->assertJsonPath('data.total_cost', 30);

        $this->assertEquals(2.0, (float) ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeA->id)->value('current_quantity'));
        $this->assertEquals(3.0, (float) ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeB->id)->value('current_quantity'));

        $transfer = StockTransfer::findOrFail($transferId);
        $entryId = $transfer->journal_entry_id;

        $this->deleteJson("/api/stock-transfers/{$transferId}")->assertOk();

        $this->assertSoftDeleted('stock_transfers', ['id' => $transferId]);
        $this->assertSoftDeleted('journal_entries', ['id' => $entryId]);
        $this->assertEquals(5.0, (float) ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeA->id)->value('current_quantity'));
        $this->assertEquals(0.0, (float) ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeB->id)->value('current_quantity'));
    }

    public function test_store_scoped_user_can_pick_any_destination_and_is_isolated(): void
    {
        $branchRole = Role::firstOrCreate(['name' => 'Branch Transfer Clerk', 'guard_name' => 'api']);
        $branchRole->syncPermissions([
            'stock_transfer.view',
            'stock_transfer.draft',
            'stock_transfer.confirm',
            'stock_transfer.delete',
        ]);

        $branchUser = User::factory()->create(['store_id' => $this->storeA->id]);
        $branchUser->assignRole($branchRole);

        $product = $this->createProductItem('صنف فرع', 10.0, false);
        $this->seedStock($product['item'], $this->storeA, 10);
        $this->seedStock($product['item'], $this->storeB, 10);

        // إنشاء تحويل من storeB إلى storeC (لا يخص storeA) بواسطة الأدمن
        Sanctum::actingAs($this->superAdmin, ['*']);
        $unrelated = $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeB->id,
            'to_store_id'   => $this->storeC->id,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 2],
            ],
        ])->assertCreated()->json('data.id');

        // إنشاء تحويل وارد إلى storeA
        $incoming = $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeB->id,
            'to_store_id'   => $this->storeA->id,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 2],
            ],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($branchUser, ['*']);

        // القائمة العادية ما زالت معزولة بمخزن الموظف فقط
        $normalStores = $this->getJson('/api/lookups/stores')->assertOk()->json('data');
        $this->assertCount(1, $normalStores);
        $this->assertSame($this->storeA->id, $normalStores[0]['id']);

        // قائمة الوجهات للتحويل تُظهر كل المخازن النشطة
        $destStores = $this->getJson('/api/lookups/stores?for_transfer_destination=1&is_active=1')->assertOk()->json('data');
        $this->assertCount(3, $destStores);

        // موظف الفرع المقيّد بمخزن يُمنع من الاعتماد المباشر لتحويل صادر لمخزن آخر (يجب حفظه كمسودة ليؤكده المستلم)
        $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeB->id,
            'to_store_id'   => $this->storeC->id,
            'status'        => StockTransfer::STATUS_CONFIRMED,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 3],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['status']);

        // فرض from_store_id إلى مخزن الموظف عند حفظ المسودة حتى لو حاول إرسال storeB
        $created = $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeB->id,
            'to_store_id'   => $this->storeC->id,
            'status'        => StockTransfer::STATUS_DRAFT,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 3],
            ],
        ])->assertCreated();

        $this->assertSame($this->storeA->id, $created->json('data.from_store_id'));
        $this->assertFalse($created->json('data.can_confirm'));
        $this->assertTrue($created->json('data.can_delete'));

        // يمكن عرض التحويل الوارد لمخزنه، ولكن ممنوع من حذف تحويل صادر من مخزن آخر أو عرض تحويل غير مرتبط به
        $this->getJson("/api/stock-transfers/{$incoming}")->assertOk();
        $this->deleteJson("/api/stock-transfers/{$incoming}")->assertForbidden();
        $this->getJson("/api/stock-transfers/{$unrelated}")->assertForbidden();
    }

    public function test_receiver_store_and_cost_center_user_can_confirm_incoming_transfers(): void
    {
        $branchRole = Role::firstOrCreate(['name' => 'Branch Receiver Clerk', 'guard_name' => 'api']);
        $branchRole->syncPermissions([
            'stock_transfer.view',
            'stock_transfer.draft',
            'stock_transfer.confirm',
            'stock_transfer.update',
            'stock_transfer.delete',
        ]);

        $ccA = CostCenter::create(['code' => 'CCA', 'name' => 'فرع أ', 'is_active' => true]);
        $ccB = CostCenter::create(['code' => 'CCB', 'name' => 'فرع ب', 'is_active' => true]);
        $ccC = CostCenter::create(['code' => 'CCC', 'name' => 'فرع ج', 'is_active' => true]);

        $this->storeA->update(['cost_center_id' => $ccA->id]);
        $this->storeB->update(['cost_center_id' => $ccB->id]);
        $this->storeC->update(['cost_center_id' => $ccC->id]);

        $storeB2 = Store::create([
            'name'           => 'مخزن فرع ب الفرعي',
            'account_id'     => $this->inventoryAccount->id,
            'cost_center_id' => $ccB->id,
            'is_active'      => true,
        ]);

        $senderStoreUser = User::factory()->create(['store_id' => $this->storeA->id]);
        $senderStoreUser->assignRole($branchRole);

        $receiverCcUser = User::factory()->create(['store_id' => null, 'cost_center_id' => $ccB->id]);
        $receiverCcUser->assignRole($branchRole);

        $product = $this->createProductItem('صنف تأكيد مستلم', 20.0, false);
        $this->seedStock($product['item'], $this->storeA, 15);
        $this->seedStock($product['item'], $this->storeB, 10);

        // 1. المُرسل في مخزن أ ينشئ مسودة تحويل إلى مخزن ب
        Sanctum::actingAs($senderStoreUser, ['*']);
        $draftRes = $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'status'        => StockTransfer::STATUS_DRAFT,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 5],
            ],
        ])->assertCreated();

        $draftId = $draftRes->json('data.id');

        // المُرسل ممنوع من تأكيد استلام شحنته الصادرة لمخزن آخر
        $this->postJson("/api/stock-transfers/{$draftId}/confirm")->assertForbidden();

        // 2. مستخدم مركز التكلفة (فرع ب) يرى الشحنة ضمن pending_incoming ويؤكد استلامها
        Sanctum::actingAs($receiverCcUser, ['*']);
        $listRes = $this->getJson('/api/stock-transfers?direction=pending_incoming')->assertOk();
        $this->assertSame(1, $listRes->json('summary.pending_incoming_count'));
        $this->assertCount(1, $listRes->json('data'));
        $this->assertTrue($listRes->json('data.0.is_incoming'));
        $this->assertTrue($listRes->json('data.0.can_confirm'));
        $this->assertFalse($listRes->json('data.0.can_edit'));
        $this->assertFalse($listRes->json('data.0.can_delete'));

        $this->postJson("/api/stock-transfers/{$draftId}/confirm")->assertOk();

        $confirmed = StockTransfer::findOrFail($draftId);
        $this->assertTrue($confirmed->isConfirmed());
        $this->assertSame($receiverCcUser->id, $confirmed->confirmed_by);
        $this->assertEquals(10.0, (float) ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeA->id)->value('current_quantity'));
        $this->assertEquals(15.0, (float) ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeB->id)->value('current_quantity'));

        // 2ب. بعد تأكيد الاستلام: لا يستطيع المرسل المقيّد تعديل السند أو حذفه حتى لو كان يملك صلاحيتي update و delete
        Sanctum::actingAs($senderStoreUser, ['*']);
        $senderViewConfirmed = $this->getJson("/api/stock-transfers/{$draftId}")->assertOk();
        $this->assertFalse($senderViewConfirmed->json('data.can_edit'));
        $this->assertFalse($senderViewConfirmed->json('data.can_delete'));
        $this->assertFalse($senderViewConfirmed->json('data.can_confirm'));

        $this->putJson("/api/stock-transfers/{$draftId}", [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'status'        => StockTransfer::STATUS_CONFIRMED,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 2],
            ],
        ])->assertForbidden();

        $this->deleteJson("/api/stock-transfers/{$draftId}")->assertForbidden();

        // 2ج. العودة لمستخدم مركز التكلفة (فرع ب) لبقية السيناريو
        Sanctum::actingAs($receiverCcUser, ['*']);

        // 3. مستخدم مركز التكلفة (فرع ب) يستطيع التحويل المباشر بين مخزنين داخل نفس مركز تكلفته (storeB -> storeB2)
        $internalRes = $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeB->id,
            'to_store_id'   => $storeB2->id,
            'status'        => StockTransfer::STATUS_CONFIRMED,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 4],
            ],
        ])->assertCreated();

        $this->assertSame(StockTransfer::STATUS_CONFIRMED, $internalRes->json('data.status'));
        $this->assertFalse($internalRes->json('data.can_edit'));
        $this->assertFalse($internalRes->json('data.can_delete'));
        $this->assertEquals(11.0, (float) ItemStock::where('item_id', $product['item']->id)->where('store_id', $this->storeB->id)->value('current_quantity'));
        $this->assertEquals(4.0, (float) ItemStock::where('item_id', $product['item']->id)->where('store_id', $storeB2->id)->value('current_quantity'));

        // 4. ويُمنع من الاعتماد المباشر لتحويل صادر لفرع آخر (storeB -> storeC)
        $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2026-12-20',
            'from_store_id' => $this->storeB->id,
            'to_store_id'   => $this->storeC->id,
            'status'        => StockTransfer::STATUS_CONFIRMED,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 2],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['status']);

        // 5. تثبيت التاريخ على السيرفر ومنع تغييره عند الإنشاء أو التعديل
        Sanctum::actingAs($this->superAdmin, ['*']);
        $dateLockedRes = $this->postJson('/api/stock-transfers', [
            'transfer_date' => '2020-01-01',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'status'        => StockTransfer::STATUS_DRAFT,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 1],
            ],
        ])->assertCreated();

        $today = now()->toDateString();
        $dateLockedId = $dateLockedRes->json('data.id');
        $this->assertSame($today, $dateLockedRes->json('data.transfer_date'));

        $updatedDateRes = $this->putJson("/api/stock-transfers/{$dateLockedId}", [
            'transfer_date' => '2019-05-05',
            'from_store_id' => $this->storeA->id,
            'to_store_id'   => $this->storeB->id,
            'status'        => StockTransfer::STATUS_DRAFT,
            'items'         => [
                ['item_id' => $product['item']->id, 'item_unit_id' => $product['piece']->id, 'quantity' => 2],
            ],
        ])->assertOk();

        $this->assertSame($today, $updatedDateRes->json('data.transfer_date'));
    }
}
