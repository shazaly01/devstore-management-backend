<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ReportPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_26_080723_split_report_permissions.php';

    /**
     * كل مسار تقرير والصلاحية الوحيدة التي تفتحه
     */
    private const ENDPOINTS = [
        'inventory/current-stock'           => 'report.current_stock',
        'inventory/stock-card/items'        => 'report.stock_card',
        'inventory/stock-card'              => 'report.stock_card',
        'inventory/valuation'               => 'report.stock_valuation',
        'inventory/adjustments-summary'     => 'report.adjustments_summary',
        'financial/account-ledger'          => 'report.account_statement',
        'financial/sub-ledger'              => 'report.sub_ledger',
        'financial/sub-ledger-summary'      => 'report.sub_ledger_summary',
        'financial/trial-balance'           => 'report.trial_balance',
        'financial/income-statement'        => 'report.income_statement',
        'financial/profit-and-loss'         => 'report.profit_and_loss',
        'financial/balance-sheet'           => 'report.balance_sheet',
        'financial/cash-flow'               => 'report.cash_flow',
        'sales/items-search'                => 'report.item_sales',
        'sales/items-summary'               => 'report.item_sales',
        'sales/representatives-performance' => 'report.representatives',
    ];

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
    }

    public function test_each_report_opens_only_with_its_own_permission(): void
    {
        foreach (array_unique(array_values(self::ENDPOINTS)) as $granted) {
            $user = User::factory()->create();
            $user->givePermissionTo($granted);
            Sanctum::actingAs($user, ['*']);

            foreach (self::ENDPOINTS as $endpoint => $required) {
                $status = $this->getJson("/api/reports/{$endpoint}")->getStatusCode();

                if ($required === $granted) {
                    // 422 مقبولة: تعني تجاوز فحص الصلاحية والوصول للتحقق من الفلاتر الإلزامية
                    $this->assertContains($status, [200, 422], "{$granted} يجب أن تفتح {$endpoint} (الحالة {$status})");
                } else {
                    $this->assertSame(403, $status, "{$granted} يجب ألا تفتح {$endpoint}");
                }
            }
        }
    }

    public function test_whatsapp_permissions_and_sales_representative_role_do_not_open_reports(): void
    {
        $whatsAppUser = User::factory()->create();
        $whatsAppUser->givePermissionTo(['report.financial', 'report.inventory']);

        $repUser = User::factory()->create();
        $repUser->assignRole('Sales Representative');

        foreach ([$whatsAppUser, $repUser] as $user) {
            Sanctum::actingAs($user, ['*']);
            foreach (array_keys(self::ENDPOINTS) as $endpoint) {
                $this->getJson("/api/reports/{$endpoint}")->assertForbidden();
            }
        }
    }

    public function test_migration_preserves_existing_access_and_rolls_back_only_new_permissions(): void
    {
        $migration = require database_path(self::MIGRATION);
        $migration->down();

        $this->assertFalse(Permission::where('name', 'report.balance_sheet')->exists());
        foreach (['report.financial', 'report.inventory', 'report.account_statement', 'report.trial_balance', 'report.sub_ledger'] as $kept) {
            $this->assertTrue(Permission::where('name', $kept)->exists(), "{$kept} يجب ألا تُحذف عند التراجع");
        }

        $financialRole = Role::create(['name' => 'محاسب اختبار', 'guard_name' => 'api']);
        $financialRole->givePermissionTo('report.financial');
        $subLedgerRole = Role::create(['name' => 'كشوفات اختبار', 'guard_name' => 'api']);
        $subLedgerRole->givePermissionTo('report.sub_ledger');
        $storeKeeper = User::factory()->create();
        $storeKeeper->givePermissionTo('report.inventory');

        $migration->up();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $inventoryReports = ['report.adjustments_summary', 'report.current_stock', 'report.stock_card', 'report.stock_valuation'];
        $financialReports = array_diff(array_unique(array_values(self::ENDPOINTS)), $inventoryReports);

        $this->assertEqualsCanonicalizing(
            array_merge(['report.financial'], $financialReports),
            $financialRole->fresh()->permissions->pluck('name')->all()
        );
        $this->assertSame(['report.sub_ledger'], $subLedgerRole->fresh()->permissions->pluck('name')->all());
        $this->assertEqualsCanonicalizing(
            array_merge(['report.inventory'], $inventoryReports),
            $storeKeeper->fresh()->permissions->pluck('name')->all()
        );
    }

    public function test_roles_screen_shows_arabic_label_for_every_report_permission(): void
    {
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('Super Admin');
        Sanctum::actingAs($superAdmin, ['*']);

        $modules = collect($this->getJson('/api/roles/permissions')->assertOk()->json('modules'));
        $reports = collect($modules->firstWhere('key', 'reports')['groups'])->flatMap(fn ($group) => $group['permissions']);

        $this->assertCount(16, $reports);
        foreach ($reports as $permission) {
            $this->assertNotSame($permission['action'], $permission['action_display'], "{$permission['name']} بلا اسم عربي");
        }
    }
}
