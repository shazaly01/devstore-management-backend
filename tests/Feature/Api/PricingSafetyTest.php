<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\Item;
use App\Models\ItemPriceHistory;
use App\Models\ItemUnit;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use Tests\ApiTestCase;

class PricingSafetyTest extends ApiTestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Category $parentCategory;
    protected Category $childCategory;
    protected Unit $piece;
    protected Unit $box;
    protected Currency $usd;
    protected Currency $sar;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(\App\Http\Middleware\CheckLicenseStatus::class);

        $this->user = User::factory()->create(['email' => 'admin_pricing@test.com']);
        Sanctum::actingAs($this->user);

        Gate::before(function ($user, $ability) {
            return $user->email === 'admin_pricing@test.com' ? true : null;
        });

        $this->parentCategory = Category::factory()->create(['name' => 'أدوية']);
        $this->childCategory = Category::factory()->create([
            'name'      => 'مضادات',
            'parent_id' => $this->parentCategory->id,
        ]);

        // ضمان وجود path شجري متوافق مع منطق الفلترة
        $this->parentCategory->update(['path' => $this->parentCategory->id . '/']);
        $this->childCategory->update(['path' => $this->parentCategory->id . '/' . $this->childCategory->id . '/']);

        $this->piece = Unit::create(['name' => 'حبة', 'short_name' => 'pcs', 'is_active' => true]);
        $this->box = Unit::create(['name' => 'علبة', 'short_name' => 'box', 'is_active' => true]);

        $this->usd = Currency::create(['name' => 'الدولار الأمريكي', 'code' => 'USD', 'symbol' => '$', 'is_default' => false, 'is_active' => true]);
        $this->sar = Currency::create(['name' => 'الريال السعودي', 'code' => 'SAR', 'symbol' => 'ر.س', 'is_default' => false, 'is_active' => true]);
    }

    public function test_latest_exchange_rate_breaks_same_day_ties_by_id(): void
    {
        $today = now()->toDateString();

        ExchangeRate::create([
            'currency_id' => $this->usd->id,
            'rate'        => 2500,
            'rate_date'   => $today,
            'user_id'     => $this->user->id,
        ]);

        ExchangeRate::create([
            'currency_id' => $this->usd->id,
            'rate'        => 2800,
            'rate_date'   => $today,
            'user_id'     => $this->user->id,
        ]);

        $latest = Currency::with('latestExchangeRate')->find($this->usd->id);
        $this->assertEquals(2800.0, (float) $latest->latestExchangeRate->rate);
    }

    public function test_bulk_reprice_preview_never_mixes_currencies_and_reports_exclusions(): void
    {
        $usdItem = Item::create([
            'category_id'          => $this->childCategory->id,
            'name'                 => 'صنف دولار',
            'item_type'            => 'product',
            'profit_margin'        => 20,
            'purchase_currency_id' => $this->usd->id,
            'pricing_policy'       => 'auto_indexed',
            'rounding_rule'        => 'nearest_100',
            'base_unit_id'         => $this->piece->id,
            'is_active'            => true,
        ]);
        ItemUnit::create([
            'item_id'           => $usdItem->id,
            'unit_id'           => $this->piece->id,
            'conversion_factor' => 1,
            'cost'              => 1000,
            'foreign_cost'      => 1,
            'price'             => 1200,
        ]);

        $sarItem = Item::create([
            'category_id'          => $this->childCategory->id,
            'name'                 => 'صنف ريال',
            'item_type'            => 'product',
            'profit_margin'        => 20,
            'purchase_currency_id' => $this->sar->id,
            'pricing_policy'       => 'manual',
            'rounding_rule'        => 'none',
            'base_unit_id'         => $this->piece->id,
            'is_active'            => true,
        ]);
        ItemUnit::create([
            'item_id'           => $sarItem->id,
            'unit_id'           => $this->piece->id,
            'conversion_factor' => 1,
            'cost'              => 500,
            'foreign_cost'      => 2,
            'price'             => 600,
        ]);

        $localItem = Item::create([
            'category_id'   => $this->childCategory->id,
            'name'          => 'صنف محلي',
            'item_type'     => 'product',
            'profit_margin' => 15,
            'base_unit_id'  => $this->piece->id,
            'is_active'     => true,
        ]);
        ItemUnit::create([
            'item_id'           => $localItem->id,
            'unit_id'           => $this->piece->id,
            'conversion_factor' => 1,
            'cost'              => 200,
            'price'             => 250,
        ]);

        $response = $this->postJson('/api/pricing/bulk-reprice/preview', [
            'criterion_type' => 'exchange_rate',
            'currency_id'    => $this->usd->id,
            'exchange_rate'  => 2000,
            'rounding_rule'  => 'item_default',
        ]);

        $response->assertOk();
        $data = $response->json('data');
        $meta = $response->json('meta');

        $this->assertCount(1, $data);
        $this->assertEquals($usdItem->id, $data[0]['item_id']);
        $this->assertEquals(2400.0, (float) $data[0]['suggested_price']);
        $this->assertEquals('nearest_100', $data[0]['rounding_rule']);
        $this->assertEquals(1, $meta['excluded_other_currency_items']);
        $this->assertEquals(1, $meta['excluded_no_foreign_cost_items']);
    }

    public function test_apply_protects_item_margins_by_default_and_supports_price_only_mode(): void
    {
        $item = Item::create([
            'category_id'          => $this->childCategory->id,
            'name'                 => 'صنف محمي الهامش',
            'item_type'            => 'product',
            'profit_margin'        => 35,
            'purchase_currency_id' => $this->usd->id,
            'base_unit_id'         => $this->piece->id,
            'is_active'            => true,
        ]);
        $unit = ItemUnit::create([
            'item_id'           => $item->id,
            'unit_id'           => $this->piece->id,
            'conversion_factor' => 1,
            'cost'              => 100,
            'foreign_cost'      => 1,
            'price'             => 135,
        ]);

        $res = $this->postJson('/api/pricing/bulk-reprice/apply', [
            'currency_id'   => $this->usd->id,
            'exchange_rate' => 150,
            'change_type'   => 'exchange_rate',
            'update_cost'   => false,
            'items'         => [[
                'item_id'       => $item->id,
                'item_unit_id'  => $unit->id,
                'old_price'     => 135,
                'new_price'     => 165,
                'old_cost'      => 100,
                'new_cost'      => 150,
                'profit_margin' => 10,
            ]],
        ]);

        $res->assertOk();
        $item->refresh();
        $unit->refresh();

        // الهامش والتكلفة لم يتغيرا؛ تغير سعر البيع فقط
        $this->assertEquals(35.0, (float) $item->profit_margin);
        $this->assertEquals(100.0, (float) $unit->cost);
        $this->assertEquals(165.0, (float) $unit->price);
    }

    public function test_rollback_restores_profit_margin_and_blocks_non_sequential_rollback(): void
    {
        $item = Item::create([
            'category_id'   => $this->childCategory->id,
            'name'          => 'صنف اختبار التراجع',
            'item_type'     => 'product',
            'profit_margin' => 25,
            'base_unit_id'  => $this->piece->id,
            'is_active'     => true,
        ]);
        $unit = ItemUnit::create([
            'item_id'           => $item->id,
            'unit_id'           => $this->piece->id,
            'conversion_factor' => 1,
            'cost'              => 100,
            'price'             => 125,
        ]);

        // الدفعة الأولى: تعديل السعر والتكلفة وهامش البطاقة صراحةً
        $batch1 = $this->postJson('/api/pricing/bulk-reprice/apply', [
            'change_type'         => 'target_margin',
            'update_cost'         => true,
            'update_item_margins' => true,
            'items'               => [[
                'item_id'       => $item->id,
                'item_unit_id'  => $unit->id,
                'old_price'     => 125,
                'new_price'     => 140,
                'old_cost'      => 100,
                'new_cost'      => 100,
                'profit_margin' => 40,
            ]],
        ])->assertOk()->json();

        $this->assertEquals(40.0, (float) $item->fresh()->profit_margin);

        // الدفعة الثانية على نفس الوحدة
        $batch2 = $this->postJson('/api/pricing/bulk-reprice/apply', [
            'change_type'         => 'target_margin',
            'update_cost'         => true,
            'update_item_margins' => true,
            'items'               => [[
                'item_id'       => $item->id,
                'item_unit_id'  => $unit->id,
                'old_price'     => 140,
                'new_price'     => 160,
                'old_cost'      => 100,
                'new_cost'      => 100,
                'profit_margin' => 60,
            ]],
        ])->assertOk()->json();

        // محاولة التراجع عن الدفعة الأولى قبل الثانية يجب أن تُرفض
        $this->postJson('/api/pricing/rollback', [
            'main_id' => $batch1['main_id'],
        ])->assertStatus(422);

        // التراجع بالترتيب الصحيح: الثانية ثم الأولى
        $this->postJson('/api/pricing/rollback', [
            'main_id' => $batch2['main_id'],
        ])->assertOk();
        $this->assertEquals(40.0, (float) $item->fresh()->profit_margin);
        $this->assertEquals(140.0, (float) $unit->fresh()->price);

        $this->postJson('/api/pricing/rollback', [
            'main_id' => $batch1['main_id'],
        ])->assertOk();
        $this->assertEquals(25.0, (float) $item->fresh()->profit_margin);
        $this->assertEquals(125.0, (float) $unit->fresh()->price);

        // التحقق من توثيق الهامش في الأرشيف
        $this->assertDatabaseHas('item_price_histories', [
            'item_price_history_main_id' => $batch1['main_id'],
            'item_unit_id'               => $unit->id,
            'old_profit_margin'          => 25.00,
            'new_profit_margin'          => 40.00,
        ]);
    }

    public function test_foreign_cost_reverse_markup_formula_and_only_missing_filter(): void
    {
        $item = Item::create([
            'category_id'          => $this->childCategory->id,
            'name'                 => 'صنف عكسي',
            'item_type'            => 'product',
            'profit_margin'        => 50,
            'purchase_currency_id' => $this->usd->id,
            'base_unit_id'         => $this->piece->id,
            'is_active'            => true,
        ]);

        // وحدة أولى مؤصلة مسبقاً
        ItemUnit::create([
            'item_id'           => $item->id,
            'unit_id'           => $this->piece->id,
            'conversion_factor' => 1,
            'cost'              => 100,
            'foreign_cost'      => 1,
            'price'             => 150,
        ]);

        // وحدة ثانية ينقصها foreign_cost
        $missingBox = ItemUnit::create([
            'item_id'           => $item->id,
            'unit_id'           => $this->box->id,
            'conversion_factor' => 10,
            'cost'              => 1000,
            'foreign_cost'      => null,
            'price'             => 1500,
        ]);

        $response = $this->postJson('/api/pricing/foreign-cost/preview', [
            'method'        => 'reverse_from_price_margin',
            'exchange_rate' => 100,
            'currency_id'   => $this->usd->id,
            'only_missing'  => true,
        ])->assertOk();

        $rows = $response->json('data');
        // يجب إرجاع الوحدة الناقصة فقط، وبمعادلة markup صحيحة: (150 / 1.50 / 100) * 10 = 10
        $this->assertCount(1, $rows);
        $this->assertEquals($missingBox->id, $rows[0]['item_unit_id']);
        $this->assertEquals(10.0, (float) $rows[0]['suggested_foreign_cost']);
    }

    public function test_margin_radar_excludes_services_and_zero_cost_and_includes_subcategories(): void
    {
        // خدمة لا يجب أن تظهر كصنف خاسر
        $service = Item::create([
            'category_id'   => $this->childCategory->id,
            'name'          => 'خدمة توصيل',
            'item_type'     => 'service',
            'profit_margin' => 0,
            'base_unit_id'  => $this->piece->id,
            'is_active'     => true,
        ]);
        ItemUnit::create([
            'item_id'           => $service->id,
            'unit_id'           => $this->piece->id,
            'conversion_factor' => 1,
            'cost'              => 0,
            'price'             => 50,
        ]);

        // صنف فعلي خاسر ضمن تصنيف فرعي
        $lossItem = Item::create([
            'category_id'           => $this->childCategory->id,
            'name'                  => 'صنف خاسر',
            'item_type'             => 'product',
            'profit_margin'         => 10,
            'min_margin_percentage' => 15,
            'base_unit_id'          => $this->piece->id,
            'is_active'             => true,
        ]);
        ItemUnit::create([
            'item_id'           => $lossItem->id,
            'unit_id'           => $this->piece->id,
            'conversion_factor' => 1,
            'cost'              => 100,
            'price'             => 90,
        ]);

        $response = $this->getJson('/api/pricing/radar?category_id=' . $this->parentCategory->id)
            ->assertOk();

        $rows = $response->json('data');
        $this->assertCount(1, $rows);
        $this->assertEquals($lossItem->id, $rows[0]['item_id']);
        $this->assertTrue($rows[0]['is_negative_margin']);
    }

    public function test_apply_rejects_unchanged_rows_without_creating_empty_batch(): void
    {
        $item = Item::create([
            'category_id'   => $this->childCategory->id,
            'name'          => 'صنف ثابت',
            'item_type'     => 'product',
            'profit_margin' => 20,
            'base_unit_id'  => $this->piece->id,
            'is_active'     => true,
        ]);
        $unit = ItemUnit::create([
            'item_id'           => $item->id,
            'unit_id'           => $this->piece->id,
            'conversion_factor' => 1,
            'cost'              => 100,
            'price'             => 120,
        ]);

        $this->postJson('/api/pricing/bulk-reprice/apply', [
            'change_type' => 'percentage',
            'update_cost' => true,
            'items'       => [[
                'item_id'       => $item->id,
                'item_unit_id'  => $unit->id,
                'old_price'     => 120,
                'new_price'     => 120,
                'old_cost'      => 100,
                'new_cost'      => 100,
                'profit_margin' => 20,
            ]],
        ])->assertStatus(422);

        $this->assertEquals(0, ItemPriceHistory::count());
    }
}
