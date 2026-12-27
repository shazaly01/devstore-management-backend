<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\ItemUnitPrice;
use App\Models\PriceList;
use App\Models\Store;
use App\Models\Treasury;
use App\Models\Unit;
use App\Models\User;
use App\Services\LicenseService;
use App\Services\WhatsApp\Handlers\ItemPriceInquiryHandler;
use App\Services\WhatsApp\Handlers\ItemStockQueryHandler;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PriceListSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserPriceListTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;
    private Item $item;
    private ItemUnit $piece;
    private ItemUnit $carton;
    private PriceList $listA;
    private PriceList $listB;
    private Customer $customer;
    private Treasury $treasury;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([PermissionSeeder::class, FinancialStructureSeeder::class, PriceListSeeder::class]);

        $this->mock(LicenseService::class, function ($mock) {
            $mock->shouldReceive('getStatus')->andReturn(['is_read_only' => false, 'status' => 'active', 'message' => 'active']);
            $mock->shouldReceive('ensureActiveLicense')->andReturnNull();
        });

        $this->listA = PriceList::findOrFail(1);
        $this->listB = PriceList::findOrFail(2);

        $this->store = Store::create([
            'name'       => 'السوق',
            'account_id' => Account::where('code', Account::CODE_INVENTORY)->firstOrFail()->id,
            'is_active'  => true,
        ]);

        $pieceUnit = Unit::create(['name' => 'حبة']);
        $cartonUnit = Unit::create(['name' => 'كرتونة']);
        $category = Category::create(['name' => 'عام', 'path' => '1']);
        $this->item = Item::create([
            'category_id' => $category->id, 'category_path' => '1', 'name' => 'صابون', 'item_type' => 'product',
            'base_unit_id' => $pieceUnit->id, 'is_active' => true, 'is_composite' => false, 'track_batches' => false,
        ]);
        $this->piece = ItemUnit::create(['item_id' => $this->item->id, 'unit_id' => $pieceUnit->id, 'conversion_factor' => 1, 'cost' => 10, 'price' => 20]);
        $this->carton = ItemUnit::create(['item_id' => $this->item->id, 'unit_id' => $cartonUnit->id, 'conversion_factor' => 12, 'cost' => 120, 'price' => 240]);

        // الكرتونة بلا سعر في الفئة A عمداً
        $this->listPrice($this->piece, $this->listA, 17);
        $this->listPrice($this->piece, $this->listB, 15);
        $this->listPrice($this->carton, $this->listB, 180);
        ItemStock::create(['item_id' => $this->item->id, 'store_id' => $this->store->id, 'current_quantity' => 500]);

        $this->customer = Customer::factory()->create(['price_list_id' => $this->listB->id]);
        $this->treasury = Treasury::factory()->create(['is_active' => true]);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Super Admin');
    }

    private function listPrice(ItemUnit $unit, PriceList $list, float $price): void
    {
        ItemUnitPrice::create([
            'item_id' => $this->item->id, 'item_unit_id' => $unit->id, 'price_list_id' => $list->id,
            'discount_percentage' => 0, 'price' => $price,
        ]);
    }

    private function userWith(array $permissions, ?PriceList $list): User
    {
        $role = Role::create(['name' => 'role-' . uniqid(), 'guard_name' => 'api']);
        $role->givePermissionTo($permissions);
        $user = User::factory()->create(['price_list_id' => $list?->id]);
        $user->assignRole($role);

        return $user;
    }

    private function unitsFrom(string $url): \Illuminate\Support\Collection
    {
        return collect($this->getJson($url . '?store_id=' . $this->store->id)->assertOk()->json('data.0.units'))->keyBy('id');
    }

    public function test_user_without_price_list_keeps_base_price_and_all_customer_lists(): void
    {
        Sanctum::actingAs($this->userWith(['item.view', 'sale.create'], null));

        foreach (['/api/lookups/items', '/api/items'] as $url) {
            $units = $this->unitsFrom($url);
            $this->assertEquals(20, $units[$this->piece->id]['price']);
            $this->assertEquals([17, 15], array_column($units[$this->piece->id]['prices'], 'price'));
            $this->assertEquals([180], array_column($units[$this->carton->id]['prices'], 'price'));
        }
    }

    public function test_linked_user_receives_only_his_price_and_falls_back_to_base_price(): void
    {
        Sanctum::actingAs($this->userWith(['item.view', 'sale.create'], $this->listA));

        foreach (['/api/lookups/items', '/api/items'] as $url) {
            $units = $this->unitsFrom($url);
            $this->assertEquals(17, $units[$this->piece->id]['price']);
            $this->assertSame([], $units[$this->piece->id]['prices']);
            $this->assertEquals(240, $units[$this->carton->id]['price']);
            $this->assertSame([], $units[$this->carton->id]['prices']);
        }
    }

    public function test_linked_user_who_saves_item_prices_still_receives_the_original_prices(): void
    {
        foreach (['item.update', 'purchase.draft'] as $permission) {
            Sanctum::actingAs($this->userWith(['item.view', $permission], $this->listA));

            $units = $this->unitsFrom('/api/items');
            $this->assertEquals(20, $units[$this->piece->id]['price']);
            $this->assertCount(2, $units[$this->piece->id]['prices']);

            // شاشة البيع تبقى بسعره
            $this->assertEquals(17, $this->unitsFrom('/api/lookups/items')[$this->piece->id]['price']);
        }
    }

    public function test_linked_user_can_change_the_price_inside_the_invoice(): void
    {
        Sanctum::actingAs($this->userWith(['item.view', 'sale.view', 'sale.create', 'sale.confirm'], $this->listA));

        $saleId = $this->postJson('/api/sales', [
            'invoice_type' => 'sale', 'store_id' => $this->store->id, 'treasury_id' => $this->treasury->id,
            'customer_id'  => $this->customer->id, 'invoice_date' => now()->toDateString(), 'payment_type' => 'cash',
            'subtotal'     => 38, 'grand_total' => 38,
            'items'        => [[
                'item_id' => $this->item->id, 'item_unit_id' => $this->piece->id, 'quantity' => 2,
                'unit_price' => 19, 'subtotal' => 38, 'grand_total' => 38,
            ]],
        ])->assertCreated()->json('data.id');

        // عند فتح الفاتورة يبقى السعر المحفوظ كما هو، وأسعار الوحدات البديلة بسعر المستخدم
        $line = $this->getJson('/api/sales/' . $saleId)->assertOk()->json('data.items.0');
        $this->assertEquals(19, $line['unit_price']);
        $this->assertEquals(17, collect($line['available_units'])->firstWhere('id', $this->piece->id)['price']);
    }

    public function test_whatsapp_answers_with_the_linked_price_only(): void
    {
        $user = $this->userWith(['item.view'], $this->listA);

        foreach ([ItemPriceInquiryHandler::class, ItemStockQueryHandler::class] as $handler) {
            $reply = app($handler)->handle(['intent' => 'item', 'item_name' => 'صابون', 'user' => $user]);
            $this->assertStringContainsString('17', $reply);
            $this->assertStringNotContainsString('180', $reply);
        }
    }

    public function test_user_price_list_can_be_set_kept_and_cleared(): void
    {
        Sanctum::actingAs($this->admin);
        $user = $this->userWith(['item.view'], null);
        $payload = [
            'full_name' => $user->full_name, 'username' => $user->username, 'type' => 'regular',
            'roles'     => $user->getRoleNames()->all(),
        ];

        $this->putJson('/api/users/' . $user->id, $payload + ['price_list_id' => $this->listB->id])
            ->assertOk()->assertJsonPath('data.price_list_id', $this->listB->id);
        $this->putJson('/api/users/' . $user->id, $payload)
            ->assertOk()->assertJsonPath('data.price_list_id', $this->listB->id);
        $this->putJson('/api/users/' . $user->id, $payload + ['price_list_id' => null])
            ->assertOk()->assertJsonPath('data.price_list_id', null);
        $this->putJson('/api/users/' . $user->id, $payload + ['price_list_id' => 9999])->assertUnprocessable();
    }

    public function test_price_lists_management_is_protected_and_used_lists_cannot_be_deleted(): void
    {
        Sanctum::actingAs($this->userWith(['item.view'], null));
        $this->getJson('/api/price-lists')->assertOk()->assertJsonCount(2, 'data');
        $this->postJson('/api/price-lists', ['name' => 'موزعين'])->assertForbidden();
        $this->putJson('/api/price-lists/1', ['name' => 'جملة'])->assertForbidden();
        $this->deleteJson('/api/price-lists/1')->assertForbidden();

        Sanctum::actingAs($this->userWith(['price_list.view', 'price_list.create', 'price_list.update', 'price_list.delete'], null));
        $id = $this->postJson('/api/price-lists', ['name' => 'موزعين'])->assertCreated()->json('data.id');
        $this->postJson('/api/price-lists', ['name' => 'موزعين'])->assertUnprocessable();
        $this->putJson('/api/price-lists/' . $id, ['name' => 'موزعين'])->assertOk();

        // مرتبطة بعميل (B) أو لها أسعار (A) أو مرتبطة بمستخدم
        $this->deleteJson('/api/price-lists/2')->assertUnprocessable();
        $this->deleteJson('/api/price-lists/1')->assertUnprocessable();
        $linked = $this->userWith(['item.view'], PriceList::findOrFail($id));
        $this->deleteJson('/api/price-lists/' . $id)->assertUnprocessable();
        $linked->update(['price_list_id' => null]);
        $this->deleteJson('/api/price-lists/' . $id)->assertOk();
    }

    public function test_reseeding_keeps_the_client_names(): void
    {
        $this->listA->update(['name' => 'جملة']);
        $this->seed(PriceListSeeder::class);

        $this->assertSame('جملة', $this->listA->fresh()->name);
        $this->assertSame(2, PriceList::count());
    }
}
