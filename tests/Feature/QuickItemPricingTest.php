<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\Item;
use App\Models\ItemPriceHistory;
use App\Models\ItemPriceHistoryMain;
use App\Models\ItemUnit;
use App\Models\ItemUnitPrice;
use App\Models\PriceList;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\Unit;
use App\Models\User;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QuickItemPricingTest extends TestCase
{
    use RefreshDatabase;

    private Item $item;
    private ItemUnit $piece;
    private ItemUnit $dozen;
    private ItemUnit $carton;
    private PriceList $wholesale;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, FinancialStructureSeeder::class]);

        $this->mock(LicenseService::class, function ($mock) {
            $mock->shouldReceive('getStatus')->andReturn(['is_read_only' => false, 'status' => 'active', 'message' => 'active']);
            $mock->shouldReceive('ensureActiveLicense')->andReturnNull();
        });

        $category = Category::create(['name' => 'منظفات', 'path' => '1']);
        $units = collect(['حبة', 'دستة', 'كرتونة'])->map(fn ($name) => Unit::create(['name' => $name]));

        $this->item = Item::create([
            'category_id'   => $category->id,
            'category_path' => '1',
            'name'          => 'صابون حمام',
            'item_type'     => 'product',
            'profit_margin' => 11.11,
            'base_unit_id'  => $units[0]->id,
            'is_active'     => true,
            'is_composite'  => false,
            'track_batches' => false,
        ]);

        $this->piece = $this->makeUnit($units[0], 1, 625, 694.45);
        $this->dozen = $this->makeUnit($units[1], 12, 7500, 8333.40);
        $this->carton = $this->makeUnit($units[2], 144, 90000, 100000.80);
        $this->wholesale = PriceList::create(['name' => 'جملة']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Super Admin');
        Sanctum::actingAs($this->admin);
    }

    private function makeUnit(Unit $unit, float $factor, float $cost, float $price): ItemUnit
    {
        return ItemUnit::create([
            'item_id'           => $this->item->id,
            'unit_id'           => $unit->id,
            'conversion_factor' => $factor,
            'cost'              => $cost,
            'price'             => $price,
        ]);
    }

    private function save(array $payload)
    {
        return $this->putJson("/api/items/{$this->item->id}/prices", $payload);
    }

    private function priceChange(ItemUnit $unit, float $new, ?int $listId = null, ?float $old = null): array
    {
        return ['item_unit_id' => $unit->id, 'price_list_id' => $listId, 'old_price' => $listId ? $old : (float) $unit->price, 'price' => $new];
    }

    private function rollbackLatest()
    {
        return $this->postJson('/api/pricing/rollback', ['main_id' => ItemPriceHistoryMain::latest('id')->value('id')]);
    }

    private function useDozenInDraftCount(): void
    {
        $adjustment = StockAdjustment::factory()->create(['status' => 'draft']);
        StockAdjustmentItem::factory()->create([
            'stock_adjustment_id' => $adjustment->id,
            'item_id'             => $this->item->id,
            'item_unit_id'        => $this->dozen->id,
        ]);
    }

    public function test_prices_only_payload_still_works(): void
    {
        $this->save(['prices' => [$this->priceChange($this->carton, 100000), $this->priceChange($this->dozen, 8334), $this->priceChange($this->piece, 695)]])
            ->assertOk();

        $this->assertSame([695.0, 8334.0, 100000.0], $this->item->units()->orderBy('conversion_factor')->pluck('price')->map(fn ($p) => (float) $p)->all());
        $this->assertEquals(11.11, $this->item->fresh()->profit_margin);
        $this->assertEquals(90000, $this->carton->fresh()->cost);
    }

    public function test_saves_cost_margin_and_prices_in_one_batch_and_rolls_back(): void
    {
        $this->save([
            'prices' => [
                $this->priceChange($this->carton, 144000),
                $this->priceChange($this->piece, 1000),
                $this->priceChange($this->carton, 130000, $this->wholesale->id),
            ],
            'units' => [
                ['item_unit_id' => $this->carton->id, 'old_cost' => 90000, 'cost' => 120000],
                ['item_unit_id' => $this->piece->id, 'old_cost' => 625, 'cost' => 833.3333],
            ],
            'profit_margin' => 20,
        ])->assertOk()->assertJsonPath('data.profit_margin', 20);

        $this->assertEqualsWithDelta(833.3333, (float) $this->piece->fresh()->cost, 0.00001);
        $this->assertEquals(120000, $this->carton->fresh()->cost);
        $this->assertSame(1, ItemPriceHistoryMain::count());
        $this->assertSame(3, ItemPriceHistory::count());
        $this->assertEquals(9.72, (float) ItemUnitPrice::where('item_unit_id', $this->carton->id)->value('discount_percentage'));

        $record = ItemPriceHistory::where('item_unit_id', $this->carton->id)->whereNull('price_list_id')->firstOrFail();
        $this->assertEquals([90000, 120000, 144], [$record->old_cost, $record->new_cost, $record->conversion_factor]);

        $this->rollbackLatest()->assertOk();

        $this->assertEquals([90000, 100000.80], [$this->carton->fresh()->cost, $this->carton->fresh()->price]);
        $this->assertEquals([625, 694.45], [$this->piece->fresh()->cost, $this->piece->fresh()->price]);
        $this->assertEquals(11.11, $this->item->fresh()->profit_margin);
    }

    public function test_cost_or_margin_can_be_saved_without_any_price_change(): void
    {
        $this->save(['units' => [['item_unit_id' => $this->carton->id, 'old_cost' => 90000, 'cost' => 95000]]])->assertOk();
        $this->save(['profit_margin' => 5])->assertOk();

        $this->assertEquals(95000, $this->carton->fresh()->cost);
        $this->assertEquals(100000.80, $this->carton->fresh()->price);
        $this->assertEquals(5, $this->item->fresh()->profit_margin);

        $this->save([])->assertStatus(422)->assertJsonValidationErrors('prices');
    }

    public function test_factor_of_unused_unit_can_change_and_blocks_unsafe_rollback(): void
    {
        $this->save(['prices' => [$this->priceChange($this->carton, 101000)]])->assertOk();
        $priceBatchId = ItemPriceHistoryMain::latest('id')->value('id');

        $this->save(['units' => [['item_unit_id' => $this->carton->id, 'old_conversion_factor' => 144, 'conversion_factor' => 120]]])->assertOk();
        $this->assertEquals(120, $this->carton->fresh()->conversion_factor);

        // سعر الدفعة محسوب على معامل لم يعد قائماً
        $this->rollbackLatest()->assertStatus(422);
        $this->postJson('/api/pricing/rollback', ['main_id' => $priceBatchId])->assertStatus(422);
        $this->assertEquals(101000, $this->carton->fresh()->price);
    }

    public function test_factor_is_locked_for_base_and_used_units(): void
    {
        $this->useDozenInDraftCount();

        foreach ([[$this->dozen, 12], [$this->piece, 1]] as [$unit, $factor]) {
            $this->save([
                'prices' => [$this->priceChange($this->carton, 150000)],
                'units'  => [['item_unit_id' => $unit->id, 'old_conversion_factor' => $factor, 'conversion_factor' => 10]],
            ])->assertStatus(422)->assertJsonValidationErrors('units');
            $this->assertEquals($factor, $unit->fresh()->conversion_factor);
        }

        // الرفض يلغي العملية كلها ولا يحفظ جزءاً منها
        $this->assertEquals(100000.80, $this->carton->fresh()->price);
        $this->assertSame(0, ItemPriceHistoryMain::count());
    }

    public function test_unit_usage_is_returned_only_on_request(): void
    {
        $this->useDozenInDraftCount();

        $units = collect($this->getJson("/api/items/{$this->item->id}?with_unit_usage=1")->assertOk()->json('data.units'))->keyBy('id');
        $this->assertTrue($units[$this->dozen->id]['is_used']);
        $this->assertFalse($units[$this->carton->id]['is_used']);

        $this->assertArrayNotHasKey('is_used', $this->getJson("/api/items/{$this->item->id}")->assertOk()->json('data.units.0'));
    }

    public function test_stale_values_are_rejected(): void
    {
        $stale = [
            ['units' => [['item_unit_id' => $this->carton->id, 'old_cost' => 80000, 'cost' => 95000]]],
            ['units' => [['item_unit_id' => $this->carton->id, 'old_conversion_factor' => 100, 'conversion_factor' => 120]]],
            ['prices' => [['item_unit_id' => $this->carton->id, 'price_list_id' => null, 'old_price' => 99000, 'price' => 101000]]],
        ];

        foreach ($stale as $payload) {
            $this->save($payload)->assertStatus(422)->assertJsonValidationErrors('prices');
        }
        $this->assertEquals([90000, 144], [$this->carton->fresh()->cost, $this->carton->fresh()->conversion_factor]);
    }

    public function test_foreign_cost_follows_local_cost(): void
    {
        $currency = Currency::create(['name' => 'دولار', 'code' => 'USD', 'symbol' => '$', 'is_default' => false, 'is_active' => true]);
        ExchangeRate::create(['currency_id' => $currency->id, 'rate' => 600, 'rate_date' => now()->toDateString(), 'user_id' => $this->admin->id]);
        $this->item->update(['purchase_currency_id' => $currency->id]);
        $this->carton->update(['foreign_cost' => 180]);

        $this->save(['units' => [
            ['item_unit_id' => $this->carton->id, 'old_cost' => 90000, 'cost' => 99000],
            ['item_unit_id' => $this->dozen->id, 'old_cost' => 7500, 'cost' => 8250],
        ]])->assertOk();

        // المسجلة تتبع بنفس النسبة، وغير المسجلة تُشتق من آخر سعر صرف
        $this->assertEquals(198, $this->carton->fresh()->foreign_cost);
        $this->assertEquals(13.75, $this->dozen->fresh()->foreign_cost);

        $this->rollbackLatest()->assertOk();
        $this->assertEquals([90000, 180], [$this->carton->fresh()->cost, $this->carton->fresh()->foreign_cost]);
    }

    public function test_user_without_item_update_permission_is_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->save(['units' => [['item_unit_id' => $this->carton->id, 'old_cost' => 90000, 'cost' => 95000]]])->assertForbidden();
        $this->assertEquals(90000, $this->carton->fresh()->cost);
    }
}
