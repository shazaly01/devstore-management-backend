<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\Store;
use App\Models\Unit;
use App\Models\User;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CurrentStockReportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/reports/inventory/current-stock';

    private Store $store;
    private Unit $unit;
    private Category $food;
    private Category $juices;
    private Category $cleaning;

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

        $this->store = Store::create([
            'name'       => 'المخزن الرئيسي',
            'account_id' => Account::where('code', Account::CODE_INVENTORY)->firstOrFail()->id,
            'is_active'  => true,
        ]);
        $this->unit = Unit::create(['name' => 'قطعة']);

        $this->food = Category::create(['name' => 'مواد غذائية']);
        $this->juices = Category::create(['name' => 'عصائر', 'parent_id' => $this->food->id]);
        $this->cleaning = Category::create(['name' => 'منظفات']);

        $this->createStockedItem('أرز', $this->food->id);
        $this->createStockedItem('عصير مانجو', $this->juices->id, '6281000000017');
        $this->createStockedItem('صابون', $this->cleaning->id);
        $this->createStockedItem('صنف حر', null);

        $user = User::factory()->create();
        $user->assignRole('Super Admin');
        Sanctum::actingAs($user);
    }

    public function test_rows_include_category_name_and_full_path(): void
    {
        $rows = collect($this->getJson(self::URL)->assertOk()->json('data'))->keyBy('item_name');

        $this->assertCount(4, $rows);
        $this->assertSame($this->juices->id, $rows['عصير مانجو']['category_id']);
        $this->assertSame('عصائر', $rows['عصير مانجو']['category_name']);
        $this->assertSame('مواد غذائية > عصائر', $rows['عصير مانجو']['category_full_path']);
        $this->assertSame('مواد غذائية', $rows['أرز']['category_full_path']);
        $this->assertNull($rows['صنف حر']['category_id']);
        $this->assertNull($rows['صنف حر']['category_full_path']);
    }

    public function test_category_filter_includes_subcategories_only_below_it(): void
    {
        $this->assertItemNames(['أرز', 'عصير مانجو'], ['category_id' => $this->food->id]);
        $this->assertItemNames(['عصير مانجو'], ['category_id' => $this->juices->id]);
        $this->assertItemNames(['صابون'], ['category_id' => $this->cleaning->id]);
    }

    public function test_search_matches_name_or_barcode_and_combines_with_category(): void
    {
        $this->assertItemNames(['عصير مانجو'], ['search' => 'مانجو']);
        $this->assertItemNames(['عصير مانجو'], ['search' => '6281000000017']);
        $this->assertItemNames([], ['search' => 'مانجو', 'category_id' => $this->cleaning->id]);
    }

    private function assertItemNames(array $expected, array $filters): void
    {
        $response = $this->getJson(self::URL . '?' . http_build_query($filters))->assertOk();

        $this->assertEqualsCanonicalizing($expected, array_column($response->json('data'), 'item_name'));
        $response->assertJsonPath('summary.total_items', count($expected));
    }

    private function createStockedItem(string $name, ?int $categoryId, ?string $barcode = null): void
    {
        $item = Item::create([
            'category_id'   => $categoryId,
            'name'          => $name,
            'item_type'     => 'product',
            'base_unit_id'  => $this->unit->id,
            'is_active'     => true,
            'track_batches' => false,
        ]);

        $itemUnit = ItemUnit::create([
            'item_id'           => $item->id,
            'unit_id'           => $this->unit->id,
            'conversion_factor' => 1,
            'cost'              => 10,
            'price'             => 15,
        ]);

        ItemStock::updateOrCreate(
            ['item_id' => $item->id, 'store_id' => $this->store->id],
            ['current_quantity' => 5]
        );

        if ($barcode) {
            ItemBarcode::create([
                'item_id'      => $item->id,
                'item_unit_id' => $itemUnit->id,
                'barcode'      => $barcode,
            ]);
        }
    }
}
