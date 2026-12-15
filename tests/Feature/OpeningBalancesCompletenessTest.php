<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Bank;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\JournalEntry;
use App\Models\OpeningStock;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Treasury;
use App\Models\Unit;
use App\Models\User;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\SettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OpeningBalancesCompletenessTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Setting::clearRuntimeCache();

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

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
        Sanctum::actingAs($this->admin, ['*']);
    }

    public function test_opening_stock_links_store_sub_ledger_uses_opening_type_and_reconciles_reports(): void
    {
        $fy = FiscalYear::create([
            'name'       => '2026',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
            'status'     => FiscalYear::STATUS_OPEN,
        ]);

        $inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();
        $store = Store::create([
            'name'            => 'المستودع الافتتاحي',
            'account_id'      => $inventoryAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => true,
        ]);

        $unit = Unit::create([
            'name'       => 'علبة',
            'short_name' => 'box',
            'is_active'  => true,
        ]);

        $item = Item::create([
            'name'          => 'صنف افتتاحي',
            'item_type'     => 'product',
            'profit_margin' => 20,
            'base_unit_id'  => $unit->id,
            'is_active'     => true,
        ]);

        $itemUnit = ItemUnit::create([
            'item_id'           => $item->id,
            'unit_id'           => $unit->id,
            'conversion_factor' => 1.0,
            'cost'              => 50,
            'price'             => 75,
        ]);

        // قبول تاريخ بصيغة Y-m-d القياسية من الواجهة الأمامية
        $res = $this->postJson('/api/opening-stocks', [
            'store_id'     => $store->id,
            'opening_date' => '2026-01-01',
            'notes'        => 'بضاعة أول المدة عند التأسيس',
            'items'        => [
                [
                    'item_id'      => $item->id,
                    'item_unit_id' => $itemUnit->id,
                    'quantity'     => 20,
                    'unit_cost'    => 50,
                ],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.items_count', 1)
            ->assertJsonPath('data.total_value', 1000);

        $openingStock = OpeningStock::findOrFail($res->json('data.id'));
        $journalEntry = JournalEntry::findOrFail($openingStock->journal_entry_id);

        $this->assertEquals(JournalEntry::TYPE_OPENING_BALANCE, $journalEntry->type);
        $this->assertEquals($fy->id, $journalEntry->fiscal_year_id);

        $this->assertDatabaseHas('journal_entry_lines', [
            'journal_entry_id' => $journalEntry->id,
            'account_id'       => $inventoryAccount->id,
            'sub_ledger_type'  => Store::class,
            'sub_ledger_id'    => $store->id,
            'debit'            => 1000.00,
        ]);

        $store->refresh();
        $this->assertEquals(1000.00, (float) $store->opening_balance);
        $this->assertEquals(1000.00, (float) $store->current_balance);

        // تطابق الأستاذ المساعد للمخازن مع حساب 1104 وظهورها في عمود الافتتاحي وليس الفترة
        $this->getJson("/api/reports/financial/sub-ledger-summary?sub_ledger_type=store&fiscal_year_id={$fy->id}")
            ->assertOk()
            ->assertJsonPath('grandSummary.total_opening_balance', 1000)
            ->assertJsonPath('grandSummary.total_period_debit', 0)
            ->assertJsonPath('grandSummary.total_closing_balance', 1000)
            ->assertJsonPath('grandSummary.control_account_balance', 1000)
            ->assertJsonPath('grandSummary.is_reconciled', true);

        $tb = $this->getJson("/api/reports/financial/trial-balance?fiscal_year_id={$fy->id}")
            ->assertOk()
            ->assertJsonPath('totals.total_period_debit', 0)
            ->assertJsonPath('totals.total_opening_debit', 1000)
            ->assertJsonPath('totals.total_opening_credit', 1000)
            ->assertJsonPath('totals.is_balances_balanced', true);

        $inventoryRow = collect($tb->json('data'))->firstWhere('code', Account::CODE_INVENTORY);
        $this->assertEquals(1000, $inventoryRow['opening_debit']);
        $this->assertEquals(0, $inventoryRow['period_debit']);
    }

    public function test_sub_ledgers_support_negative_opening_balances_return_fields_and_protect_closed_years(): void
    {
        $fy = FiscalYear::create([
            'name'       => '2026',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
            'status'     => FiscalYear::STATUS_OPEN,
        ]);

        // 1. عميل برصيد افتتاحي سالب (دفعة مقدمة له عند الشركة)
        $custRes = $this->postJson('/api/customers', [
            'name'            => 'عميل دفعة مقدمة',
            'phone'           => '0910000001',
            'opening_balance' => -300,
        ])->assertCreated();

        $custId = $custRes->json('data.id');
        $this->assertEquals(-300.0, (float) $custRes->json('data.opening_balance'));
        $this->assertEquals(-300.0, (float) $custRes->json('data.current_balance'));

        // 2. مورد برصيد افتتاحي سالب (دفعة مقدمة للمورد)
        $suppRes = $this->postJson('/api/suppliers', [
            'name'            => 'مورد دفعة مقدمة',
            'opening_balance' => -450,
        ])->assertCreated();

        $suppId = $suppRes->json('data.id');
        $this->assertEquals(-450.0, (float) $suppRes->json('data.opening_balance'));
        $this->assertEquals(-450.0, (float) $suppRes->json('data.current_balance'));

        // 3. بنك مكشوف (Overdraft) برصيد سالب + خزينة برصيد موجب
        $bankRes = $this->postJson('/api/banks', [
            'name'            => 'بنك جاري مكشوف',
            'opening_balance' => -200,
        ])->assertCreated();
        $bankId = $bankRes->json('data.id');
        $this->assertEquals(-200.0, (float) $bankRes->json('data.opening_balance'));
        $this->assertEquals(-200.0, (float) $bankRes->json('data.current_balance'));

        $treasuryRes = $this->postJson('/api/treasuries', [
            'name'            => 'الخزينة الرئيسية',
            'opening_balance' => 1500,
        ])->assertCreated();
        $this->assertEquals(1500.0, (float) $treasuryRes->json('data.opening_balance'));
        $this->assertEquals(1500.0, (float) $treasuryRes->json('data.current_balance'));

        // 4. مندوب مبيعات برصيد افتتاحي وظهوره في تقرير أداء المناديب
        $repRes = $this->postJson('/api/sales-representatives', [
            'code'            => 'REP-OP-1',
            'name'            => 'مندوب بافتتاحي',
            'commission_rate' => 5,
            'opening_balance' => 600,
        ])->assertCreated();
        $repId = $repRes->json('data.id');

        $this->getJson('/api/reports/sales/representatives-performance')
            ->assertOk()
            ->assertJsonPath('data.0.opening_balance', 600)
            ->assertJsonPath('summary.total_opening_balance', 600);

        // 5. إغلاق السنة المالية ثم تعديل بيانات غير مالية (مع إرسال نفس opening_balance) يجب أن ينجح
        $this->postJson("/api/fiscal-years/{$fy->id}/close")->assertOk();

        $this->putJson("/api/customers/{$custId}", [
            'name'            => 'عميل دفعة مقدمة محدث',
            'phone'           => '0999999999',
            'opening_balance' => -300,
        ])->assertOk();

        $this->putJson("/api/suppliers/{$suppId}", [
            'name'            => 'مورد دفعة مقدمة محدث',
            'opening_balance' => -450,
        ])->assertOk();

        $this->putJson("/api/banks/{$bankId}", [
            'name'            => 'بنك جاري مكشوف محدث',
            'opening_balance' => -200,
        ])->assertOk();

        $this->putJson("/api/sales-representatives/{$repId}", [
            'phone'           => '0922222222',
            'opening_balance' => 600,
        ])->assertOk();

        // أما محاولة تغيير الرصيد الافتتاحي فعلياً في سنة مغلقة فيجب رفضها
        $this->putJson("/api/customers/{$custId}", [
            'name'            => 'عميل دفعة مقدمة محدث',
            'opening_balance' => -500,
        ])->assertStatus(422);
    }

    public function test_account_crud_does_not_store_unbalanced_phantom_opening_balance(): void
    {
        $assetsParent = Account::where('code', '11')->firstOrFail();

        $account = Account::create([
            'parent_id'       => $assetsParent->id,
            'code'            => '1199',
            'name'            => 'حساب اختبار',
            'type'            => 'normal',
            'nature'          => 'debit',
            'opening_balance' => 0.00,
            'current_balance' => 0.00,
        ]);

        $res = $this->putJson("/api/accounts/{$account->id}", [
            'name'            => 'حساب اختبار محدث',
            'parent_id'       => $assetsParent->id,
            'type'            => 'normal',
            'opening_balance' => 9999,
        ])->assertOk();

        $this->assertEquals(0.0, (float) $res->json('data.opening_balance'));
        $this->assertEquals(0.0, (float) $res->json('data.current_balance'));
    }
}
