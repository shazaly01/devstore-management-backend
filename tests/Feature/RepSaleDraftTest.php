<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\ItemUnitPrice;
use App\Models\JournalEntry;
use App\Models\PriceList;
use App\Models\Sale;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Treasury;
use App\Models\Unit;
use App\Models\User;
use App\Services\LicenseService;
use App\Services\Sales\SellingPriceResolver;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * اختبارات مسودات فواتير المندوب من الجوال: الأسعار من الخادم، والمسودة بلا أثر حتى يعتمدها مسؤول المبيعات
 */
class RepSaleDraftTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Treasury $treasury;
    private SalesRepresentative $rep;
    private Customer $customer;
    private Customer $otherRepCustomer;
    private User $repUser;
    private User $manager;
    private PriceList $wholesaleList;
    private Item $item;
    private ItemUnit $pieceUnit;
    private ItemUnit $boxUnit;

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

        Setting::set('sales_enable_representatives', true, 'boolean', 'sales');
        Setting::set('sales_enable_installments', false, 'boolean', 'sales');
        Setting::set('inventory_enable_batches', false, 'boolean', 'inventory');

        $this->store = Store::create([
            'name'       => 'مخزن المندوب',
            'account_id' => Account::where('code', Account::CODE_INVENTORY)->firstOrFail()->id,
            'is_active'  => true,
        ]);

        $this->treasury = Treasury::create([
            'name'            => 'عهدة المندوب',
            'account_id'      => Account::where('code', Account::CODE_TREASURY)->firstOrFail()->id,
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => true,
        ]);

        $repsAccountId = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->firstOrFail()->id;
        $this->rep = SalesRepresentative::create([
            'code' => 'REP-S', 'name' => 'مندوب المبيعات', 'account_id' => $repsAccountId, 'commission_rate' => 2, 'is_active' => true,
        ]);
        $otherRep = SalesRepresentative::create([
            'code' => 'REP-O', 'name' => 'مندوب آخر', 'account_id' => $repsAccountId, 'commission_rate' => 2, 'is_active' => true,
        ]);

        $this->wholesaleList = PriceList::create(['name' => 'جملة', 'is_default' => false]);

        $customersAccountId = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail()->id;
        $this->customer = Customer::create([
            'name' => 'صيدلية الجملة', 'account_id' => $customersAccountId, 'opening_balance' => 0, 'current_balance' => 900,
            'credit_limit' => 1000, 'price_list_id' => $this->wholesaleList->id, 'sales_representative_id' => $this->rep->id,
        ]);
        $this->otherRepCustomer = Customer::create([
            'name' => 'عميل مندوب آخر', 'account_id' => $customersAccountId, 'opening_balance' => 0, 'current_balance' => 0,
            'sales_representative_id' => $otherRep->id,
        ]);

        $piece = Unit::create(['name' => 'شريط']);
        $box = Unit::create(['name' => 'علبة']);
        $category = Category::create(['name' => 'أدوية', 'is_active' => true]);

        $this->item = Item::create([
            'name'          => 'بنادول',
            'item_type'     => 'storable',
            'category_id'   => $category->id,
            'base_unit_id'  => $piece->id,
            'is_active'     => true,
            'track_batches' => false,
        ]);
        $this->pieceUnit = ItemUnit::create([
            'item_id' => $this->item->id, 'unit_id' => $piece->id, 'conversion_factor' => 1, 'cost' => 50, 'price' => 100,
        ]);
        $this->boxUnit = ItemUnit::create([
            'item_id' => $this->item->id, 'unit_id' => $box->id, 'conversion_factor' => 10, 'cost' => 500, 'price' => 1000,
        ]);
        // سعر قائمة الجملة للشريط أقل من السعر الافتراضي
        ItemUnitPrice::create([
            'item_id' => $this->item->id, 'item_unit_id' => $this->pieceUnit->id, 'price_list_id' => $this->wholesaleList->id,
            'discount_percentage' => 0, 'price' => 80,
        ]);
        ItemStock::create(['item_id' => $this->item->id, 'store_id' => $this->store->id, 'current_quantity' => 30]);

        $this->manager = User::factory()->create();
        $this->manager->assignRole('Super Admin');

        $this->repUser = User::factory()->create([
            'sales_representative_id' => $this->rep->id,
            'store_id'                => $this->store->id,
            'treasury_id'             => $this->treasury->id,
        ]);
        $this->repUser->assignRole(Role::where('name', 'Sales Representative')->where('guard_name', 'api')->firstOrFail());
    }

    public function test_linked_price_list_of_the_rep_user_wins_over_the_customer_list(): void
    {
        $repList = PriceList::create(['name' => 'سعر المندوب', 'is_default' => false]);
        ItemUnitPrice::create([
            'item_id' => $this->item->id, 'item_unit_id' => $this->pieceUnit->id, 'price_list_id' => $repList->id,
            'discount_percentage' => 0, 'price' => 90,
        ]);
        $this->repUser->update(['price_list_id' => $repList->id]);
        Sanctum::actingAs($this->repUser->fresh(), ['*']);

        $units = collect($this->getJson('/api/rep/items?customer_id=' . $this->customer->id . '&search=بنادول')
            ->assertOk()->json('data.0.units'))->keyBy('id');
        $this->assertEquals(90, $units[$this->pieceUnit->id]['price']);
        $this->assertEquals(1000, $units[$this->boxUnit->id]['price']);
    }

    public function test_catalog_suggests_largest_unit_when_store_prefers_it(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);
        $url = '/api/rep/items?customer_id=' . $this->customer->id . '&search=بنادول';

        $this->store->update(['default_to_largest_unit' => true]);
        $response = $this->getJson($url)->assertOk()
            ->assertJsonPath('data.0.default_unit_id', $this->boxUnit->id);
        $this->assertCount(2, $response->json('data.0.units'));
    }

    public function test_catalog_shows_customer_prices_and_store_stock_without_costs(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);

        $response = $this->getJson('/api/rep/items?customer_id=' . $this->customer->id . '&search=بنادول')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->item->id)
            ->assertJsonPath('data.0.tracks_stock', true)
            ->assertJsonPath('data.0.default_unit_id', $this->pieceUnit->id);

        $units = collect($response->json('data.0.units'))->keyBy('id');
        $this->assertEquals(80.0, $units[$this->pieceUnit->id]['price']);
        $this->assertEquals(1000.0, $units[$this->boxUnit->id]['price']);
        $this->assertEquals(3.0, $units[$this->boxUnit->id]['available']);
        $this->assertEquals(30.0, $response->json('data.0.sellable_stock'));
        $this->assertStringNotContainsString('cost', json_encode($response->json('data.0')));

        $this->getJson('/api/rep/items?customer_id=' . $this->otherRepCustomer->id)
            ->assertStatus(422)
            ->assertJsonValidationErrors('customer_id');
    }

    public function test_draft_uses_server_prices_has_no_effects_and_resend_is_idempotent(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);

        $payload = $this->payload([
            'items' => [
                // سعر وخصم مرسلان من الجوال يجب تجاهلهما تماماً
                ['item_id' => $this->item->id, 'item_unit_id' => $this->pieceUnit->id, 'quantity' => 5, 'unit_price' => 1, 'discount_amount' => 50],
                ['item_id' => $this->item->id, 'item_unit_id' => $this->boxUnit->id, 'quantity' => 1],
            ],
        ]);

        $first = $this->postJson('/api/rep/sales', $payload)
            ->assertCreated()
            ->assertJsonPath('data.status', Sale::STATUS_DRAFT)
            ->assertJsonPath('data.can_edit', true)
            ->assertJsonPath('data.grand_total', 1400);

        $sale = Sale::with('items')->findOrFail($first->json('data.id'));
        $this->assertSame(Sale::SOURCE_REP_APP, $sale->source);
        $this->assertSame($this->rep->id, $sale->sales_representative_id);
        $this->assertSame($this->store->id, (int) $sale->store_id);
        $this->assertSame('credit', $sale->payment_type);
        $this->assertEquals(0.0, (float) $sale->discount_amount);
        $this->assertEqualsCanonicalizing([80.0, 1000.0], $sale->items->pluck('unit_price')->map(fn ($p) => (float) $p)->all());
        $this->assertEquals(0.0, (float) $sale->items->sum('discount_amount'));

        // المسودة بلا أثر مخزني أو مالي
        $this->assertSame(0, JournalEntry::count());
        $this->assertEquals(30.0, (float) ItemStock::where('item_id', $this->item->id)->value('current_quantity'));

        $this->postJson('/api/rep/sales', $payload)
            ->assertOk()
            ->assertJsonPath('data.id', $sale->id);
        $this->assertSame(1, Sale::count());

        $this->getJson('/api/rep/summary')
            ->assertOk()
            ->assertJsonPath('data.pending_drafts.sales', 1)
            ->assertJsonPath('data.sale_context.enabled', true)
            ->assertJsonPath('data.sale_context.cash', true);
    }

    public function test_preview_warns_on_shortage_and_credit_limit_and_stock_control_blocks(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);

        $preview = $this->postJson('/api/rep/sales/preview', [
            'customer_id'  => $this->customer->id,
            'payment_type' => 'credit',
            'items'        => [
                ['item_id' => $this->item->id, 'item_unit_id' => $this->boxUnit->id, 'quantity' => 4],
            ],
        ])->assertOk()
            ->assertJsonPath('data.grand_total', 4000)
            ->assertJsonPath('data.lines.0.unit_name', 'علبة');

        $warnings = implode(' | ', $preview->json('data.warnings'));
        $this->assertStringContainsString('نقص رصيد', $warnings);
        $this->assertStringContainsString('حد الائتمان', $warnings);

        // بدون التحكم في المخزون: النقص تنبيه فقط وتُحفظ المسودة
        $this->postJson('/api/rep/sales', $this->payload([
            'items' => [['item_id' => $this->item->id, 'item_unit_id' => $this->boxUnit->id, 'quantity' => 4]],
        ]))->assertCreated();

        // مع التحكم في المخزون: يُمنع تجاوز الرصيد
        $this->repUser->update(['stock_control' => true]);
        $this->postJson('/api/rep/sales', $this->payload([
            'items' => [['item_id' => $this->item->id, 'item_unit_id' => $this->boxUnit->id, 'quantity' => 4]],
        ]))->assertStatus(422)
            ->assertJsonValidationErrors('items.0.quantity');
    }

    public function test_rep_cannot_sell_to_other_rep_customer_or_without_store_or_treasury(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);

        $this->postJson('/api/rep/sales', $this->payload(['customer_id' => $this->otherRepCustomer->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('customer_id');

        $this->repUser->update(['treasury_id' => null]);
        $this->postJson('/api/rep/sales', $this->payload(['payment_type' => 'cash']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_type');

        $this->repUser->update(['store_id' => null]);
        $this->postJson('/api/rep/sales', $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('store_id');

        $this->getJson('/api/rep/summary')
            ->assertOk()
            ->assertJsonPath('data.sale_context.enabled', false);

        $this->assertSame(0, Sale::count());
    }

    public function test_rep_edits_and_deletes_only_pending_app_drafts_and_manager_confirms(): void
    {
        Sanctum::actingAs($this->repUser, ['*']);

        $saleId = $this->postJson('/api/rep/sales', $this->payload())->assertCreated()->json('data.id');

        $this->putJson("/api/rep/sales/{$saleId}", [
            'payment_type' => 'credit',
            'notes'        => 'التسليم صباحاً',
            'items'        => [['item_id' => $this->item->id, 'item_unit_id' => $this->pieceUnit->id, 'quantity' => 7]],
        ])->assertOk()
            ->assertJsonPath('data.grand_total', 560)
            ->assertJsonPath('data.notes', 'التسليم صباحاً')
            ->assertJsonPath('data.items.0.quantity', 7);

        $this->getJson("/api/rep/sales/{$saleId}")
            ->assertOk()
            ->assertJsonPath('data.customer.id', $this->customer->id);

        $this->getJson('/api/rep/sales?status=draft')
            ->assertOk()
            ->assertJsonPath('data.0.id', $saleId)
            ->assertJsonPath('data.0.items_count', 1);

        // مسؤول المبيعات يعتمد المسودة من شاشة الفواتير الحالية
        Sanctum::actingAs($this->manager, ['*']);
        $this->postJson("/api/sales/{$saleId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', Sale::STATUS_CONFIRMED)
            ->assertJsonPath('data.source', Sale::SOURCE_REP_APP);
        $this->assertEquals(23.0, (float) ItemStock::where('item_id', $this->item->id)->value('current_quantity'));

        // بعد الاعتماد لا يستطيع المندوب التعديل أو الحذف
        Sanctum::actingAs($this->repUser, ['*']);
        $this->putJson("/api/rep/sales/{$saleId}", [
            'payment_type' => 'credit',
            'items'        => [['item_id' => $this->item->id, 'item_unit_id' => $this->pieceUnit->id, 'quantity' => 1]],
        ])->assertForbidden();
        $this->deleteJson("/api/rep/sales/{$saleId}")->assertForbidden();

        // مسودة جديدة تُحذف قبل الاعتماد
        $secondId = $this->postJson('/api/rep/sales', $this->payload())->assertCreated()->json('data.id');
        $this->deleteJson("/api/rep/sales/{$secondId}")->assertOk();
        $this->assertSoftDeleted('sales', ['id' => $secondId]);
    }

    public function test_rep_cannot_view_other_rep_sales_or_manage_web_drafts(): void
    {
        Sanctum::actingAs($this->manager, ['*']);
        $otherSale = Sale::create([
            'invoice_type' => 'sale', 'status' => Sale::STATUS_DRAFT, 'source' => Sale::SOURCE_WEB,
            'store_id' => $this->store->id, 'customer_id' => $this->otherRepCustomer->id,
            'sales_representative_id' => $this->otherRepCustomer->sales_representative_id,
            'user_id' => $this->manager->id, 'invoice_date' => now(), 'payment_type' => 'credit',
            'subtotal' => 100, 'discount_amount' => 0, 'tax_amount' => 0, 'grand_total' => 100,
        ]);
        $webDraftForRep = Sale::create([
            'invoice_type' => 'sale', 'status' => Sale::STATUS_DRAFT, 'source' => Sale::SOURCE_WEB,
            'store_id' => $this->store->id, 'customer_id' => $this->customer->id,
            'sales_representative_id' => $this->rep->id,
            'user_id' => $this->manager->id, 'invoice_date' => now(), 'payment_type' => 'credit',
            'subtotal' => 100, 'discount_amount' => 0, 'tax_amount' => 0, 'grand_total' => 100,
        ]);

        Sanctum::actingAs($this->repUser, ['*']);
        $this->getJson("/api/rep/sales/{$otherSale->id}")->assertForbidden();

        $this->getJson("/api/rep/sales/{$webDraftForRep->id}")
            ->assertOk()
            ->assertJsonPath('data.can_edit', false);
        $this->deleteJson("/api/rep/sales/{$webDraftForRep->id}")->assertForbidden();
    }

    public function test_share_link_and_customer_phone_appear_only_after_confirmation(): void
    {
        $this->customer->update(['phone' => '0912345678']);

        Sanctum::actingAs($this->repUser, ['*']);
        $saleId = $this->postJson('/api/rep/sales', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.pdf_url', null)
            ->assertJsonPath('data.customer.phone', '0912345678')
            ->json('data.id');

        Sanctum::actingAs($this->manager, ['*']);
        $this->postJson("/api/sales/{$saleId}/confirm")->assertOk();

        Sanctum::actingAs($this->repUser, ['*']);
        /** @var Sale $sale */
        $sale = Sale::query()->whereKey($saleId)->firstOrFail();

        $this->getJson('/api/rep/sales')
            ->assertOk()
            ->assertJsonPath('data.0.id', $saleId)
            ->assertJsonPath('data.0.pdf_url', $sale->pdf_url)
            ->assertJsonPath('data.0.customer.phone', '0912345678');

        $this->assertStringContainsString($sale->uuid, (string) $sale->pdf_url);

        $this->getJson('/api/rep/customers/' . $this->customer->id)
            ->assertOk()
            ->assertJsonPath('data.recent_sales.0.pdf_url', $sale->pdf_url);
    }

    public function test_price_resolver_prefers_customer_list_then_unit_price_then_any_list(): void
    {
        $resolver = app(SellingPriceResolver::class);
        $piece = $this->pieceUnit->fresh('prices');

        $this->assertEquals(80.0, $resolver->resolve($piece, $this->wholesaleList->id));
        $this->assertEquals(100.0, $resolver->resolve($piece, null));

        $piece->update(['price' => 0]);
        $this->assertEquals(80.0, $resolver->resolve($piece->fresh('prices'), null));
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'uuid'         => (string) Str::uuid(),
            'customer_id'  => $this->customer->id,
            'payment_type' => 'credit',
            'notes'        => null,
            'items'        => [
                ['item_id' => $this->item->id, 'item_unit_id' => $this->pieceUnit->id, 'quantity' => 2],
            ],
        ], $overrides);
    }
}
