<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\Treasury;
use App\Models\User;
use App\Models\Voucher;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SplitVoucherPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private Account $expenseAccount;
    private Account $customerAccount;
    private Account $treasuryAccount;
    private Expense $expense;
    private Customer $customer;
    private Treasury $treasury;
    private Voucher $paymentVoucher;
    private Voucher $receiptVoucher;
    private User $paymentOnlyUser;
    private User $receiptOnlyUser;
    private User $noPermUser;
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

        $this->expenseAccount  = Account::where('code', Account::CODE_EXPENSES)->firstOrFail();
        $this->customerAccount = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();
        $this->treasuryAccount = Account::where('code', Account::CODE_TREASURY)->firstOrFail();

        $this->treasury = Treasury::create([
            'name'            => 'خزينة رئيسية',
            'account_id'      => $this->treasuryAccount->id,
            'opening_balance' => 10000,
            'current_balance' => 10000,
            'is_active'       => true,
        ]);

        $this->expense = Expense::create([
            'name'            => 'كهرباء',
            'account_id'      => $this->expenseAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $this->customer = Customer::create([
            'name'            => 'عميل تجريبي',
            'account_id'      => $this->customerAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $creator = User::factory()->create();

        $this->paymentVoucher = Voucher::create([
            'voucher_type'    => 'payment',
            'account_id'      => $this->expenseAccount->id,
            'sub_ledger_type' => Expense::class,
            'sub_ledger_id'   => $this->expense->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 150,
            'voucher_date'    => now()->toDateString(),
            'notes'           => 'سند صرف تجريبي',
            'user_id'         => $creator->id,
        ]);

        $this->receiptVoucher = Voucher::create([
            'voucher_type'    => 'receipt',
            'account_id'      => $this->customerAccount->id,
            'sub_ledger_type' => Customer::class,
            'sub_ledger_id'   => $this->customer->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 250,
            'voucher_date'    => now()->toDateString(),
            'notes'           => 'سند قبض تجريبي',
            'user_id'         => $creator->id,
        ]);

        $paymentRole = Role::firstOrCreate(['name' => 'Payment Clerk', 'guard_name' => 'api']);
        $paymentRole->syncPermissions([
            'payment_voucher.view', 'payment_voucher.create', 'payment_voucher.update', 'payment_voucher.delete',
        ]);
        $this->paymentOnlyUser = User::factory()->create();
        $this->paymentOnlyUser->assignRole($paymentRole);

        $receiptRole = Role::firstOrCreate(['name' => 'Receipt Clerk', 'guard_name' => 'api']);
        $receiptRole->syncPermissions([
            'receipt_voucher.view', 'receipt_voucher.create', 'receipt_voucher.update', 'receipt_voucher.delete',
        ]);
        $this->receiptOnlyUser = User::factory()->create();
        $this->receiptOnlyUser->assignRole($receiptRole);

        $this->noPermUser = User::factory()->create();

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('Super Admin');
    }

    public function test_payment_only_user_cannot_access_or_switch_to_receipt_vouchers(): void
    {
        Sanctum::actingAs($this->paymentOnlyUser, ['*']);

        // الاستعراض مع الفلتر وبدونه
        $this->getJson('/api/vouchers?voucher_type=payment')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->paymentVoucher->id);

        $this->getJson('/api/vouchers?voucher_type=receipt')->assertForbidden();

        $all = $this->getJson('/api/vouchers')->assertOk();
        $this->assertEquals([$this->paymentVoucher->id], collect($all->json('data'))->pluck('id')->all());

        // التفاصيل
        $this->getJson('/api/vouchers/' . $this->paymentVoucher->id)->assertOk();
        $this->getJson('/api/vouchers/' . $this->receiptVoucher->id)->assertForbidden();

        // الإنشاء
        $this->postJson('/api/vouchers', $this->paymentPayload())->assertCreated();
        $this->postJson('/api/vouchers', $this->receiptPayload())->assertForbidden();

        // التعديل ومنع تغيير النوع من صرف إلى قبض
        $this->putJson('/api/vouchers/' . $this->paymentVoucher->id, $this->paymentPayload(['amount' => 175]))->assertOk();
        $this->putJson('/api/vouchers/' . $this->paymentVoucher->id, $this->receiptPayload())->assertForbidden();
        $this->putJson('/api/vouchers/' . $this->receiptVoucher->id, $this->receiptPayload())->assertForbidden();

        // الحذف
        $this->deleteJson('/api/vouchers/' . $this->receiptVoucher->id)->assertForbidden();
        $this->deleteJson('/api/vouchers/' . $this->paymentVoucher->id)->assertOk();
    }

    public function test_receipt_only_user_cannot_access_or_switch_to_payment_vouchers(): void
    {
        Sanctum::actingAs($this->receiptOnlyUser, ['*']);

        $this->getJson('/api/vouchers?voucher_type=receipt')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->receiptVoucher->id);

        $this->getJson('/api/vouchers?voucher_type=payment')->assertForbidden();

        $all = $this->getJson('/api/vouchers')->assertOk();
        $this->assertEquals([$this->receiptVoucher->id], collect($all->json('data'))->pluck('id')->all());

        $this->getJson('/api/vouchers/' . $this->receiptVoucher->id)->assertOk();
        $this->getJson('/api/vouchers/' . $this->paymentVoucher->id)->assertForbidden();

        $this->postJson('/api/vouchers', $this->receiptPayload())->assertCreated();
        $this->postJson('/api/vouchers', $this->paymentPayload())->assertForbidden();

        $this->putJson('/api/vouchers/' . $this->receiptVoucher->id, $this->receiptPayload(['amount' => 300]))->assertOk();
        $this->putJson('/api/vouchers/' . $this->receiptVoucher->id, $this->paymentPayload())->assertForbidden();
        $this->putJson('/api/vouchers/' . $this->paymentVoucher->id, $this->paymentPayload())->assertForbidden();

        $this->deleteJson('/api/vouchers/' . $this->paymentVoucher->id)->assertForbidden();
        $this->deleteJson('/api/vouchers/' . $this->receiptVoucher->id)->assertOk();
    }

    public function test_user_without_voucher_permissions_is_forbidden_and_super_admin_has_full_access(): void
    {
        Sanctum::actingAs($this->noPermUser, ['*']);
        $this->getJson('/api/vouchers')->assertForbidden();
        $this->getJson('/api/vouchers/' . $this->paymentVoucher->id)->assertForbidden();
        $this->postJson('/api/vouchers', $this->paymentPayload())->assertForbidden();
        $this->deleteJson('/api/vouchers/' . $this->receiptVoucher->id)->assertForbidden();

        Sanctum::actingAs($this->superAdmin, ['*']);
        $this->getJson('/api/vouchers?voucher_type=payment')->assertOk();
        $this->getJson('/api/vouchers?voucher_type=receipt')->assertOk();
        $this->getJson('/api/vouchers')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_split_voucher_migration_copies_legacy_role_and_user_permissions_and_rolls_back(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $migration = require database_path('migrations/2026_12_20_112318_split_voucher_permissions.php');

        // 1. نعود أولاً للوضع القديم عبر down() ثم ننشئ دوراً ومستخدماً يملكان voucher.view و voucher.create فقط
        $migration->down();

        $legacyRole = Role::firstOrCreate(['name' => 'Legacy Accountant', 'guard_name' => 'api']);
        $legacyRole->syncPermissions(['voucher.view', 'voucher.create']);

        $directUser = User::factory()->create();
        $directUser->givePermissionTo('voucher.delete');

        // 2. تشغيل up() والتحقق من نقل الصلاحيات وحذف voucher.*
        $migration->up();

        $legacyRole->refresh();
        $directUser->refresh();

        $this->assertTrue($legacyRole->hasPermissionTo('payment_voucher.view'));
        $this->assertTrue($legacyRole->hasPermissionTo('receipt_voucher.view'));
        $this->assertTrue($legacyRole->hasPermissionTo('payment_voucher.create'));
        $this->assertTrue($legacyRole->hasPermissionTo('receipt_voucher.create'));
        $this->assertFalse($legacyRole->hasPermissionTo('payment_voucher.delete'));
        $this->assertFalse($legacyRole->hasPermissionTo('receipt_voucher.delete'));

        $this->assertTrue($directUser->hasDirectPermission('payment_voucher.delete'));
        $this->assertTrue($directUser->hasDirectPermission('receipt_voucher.delete'));
        $this->assertFalse(Permission::where('guard_name', 'api')->where('name', 'voucher.view')->exists());

        // 3. التحقق من down() يعيد voucher.* ويزيل الصلاحيات المنفصلة
        $migration->down();

        $legacyRole->refresh();
        $directUser->refresh();

        $this->assertTrue($legacyRole->hasPermissionTo('voucher.view'));
        $this->assertTrue($legacyRole->hasPermissionTo('voucher.create'));
        $this->assertTrue($directUser->hasDirectPermission('voucher.delete'));
        $this->assertFalse(Permission::where('guard_name', 'api')->where('name', 'payment_voucher.view')->exists());

        // إعادة الحالة الحالية للنظام
        $migration->up();
        $this->assertDatabaseHas('permissions', ['name' => 'payment_voucher.view', 'guard_name' => 'api']);
        $this->assertDatabaseHas('permissions', ['name' => 'receipt_voucher.view', 'guard_name' => 'api']);
    }

    public function test_roles_permissions_matrix_groups_and_translates_all_seeded_permissions(): void
    {
        Sanctum::actingAs($this->superAdmin, ['*']);

        $response = $this->getJson('/api/roles/permissions')->assertOk();
        $modules  = collect($response->json('modules'))->keyBy('key');

        $this->assertFalse($modules->has('other'), 'يجب ألا تسقط أي صلاحية معرّفة في صلاحيات إضافية.');

        $this->assertSame(
            ['dashboard', 'user', 'role', 'backup', 'setting'],
            collect($modules->get('system')['groups'])->pluck('key')->all()
        );
        $this->assertSame(
            ['sale', 'installment', 'customer', 'sales_representative', 'rep_portal', 'pricing'],
            collect($modules->get('sales')['groups'])->pluck('key')->all()
        );
        $this->assertSame(
            ['purchase', 'supplier'],
            collect($modules->get('purchasing')['groups'])->pluck('key')->all()
        );
        $this->assertSame(
            ['item', 'batch', 'category', 'unit', 'store', 'stock_transfer', 'opening_stock', 'stock_adjustment', 'disassembly'],
            collect($modules->get('inventory')['groups'])->pluck('key')->all()
        );
        $this->assertSame(
            ['receipt_voucher', 'payment_voucher', 'treasury', 'bank', 'expense', 'journal_entry', 'account', 'cost_center', 'fiscal_year'],
            collect($modules->get('accounting')['groups'])->pluck('key')->all()
        );
        $this->assertSame(
            ['employee'],
            collect($modules->get('hr')['groups'])->pluck('key')->all()
        );
        $this->assertSame(
            ['report'],
            collect($modules->get('reports')['groups'])->pluck('key')->all()
        );

        foreach ($modules as $module) {
            foreach ($module['groups'] as $group) {
                $this->assertNotSame($group['key'], $group['display_name'], "المجموعة {$group['key']} بلا ترجمة عربية.");
                foreach ($group['permissions'] as $permission) {
                    $this->assertNotSame($permission['action'], $permission['action_display'], "الإجراء {$permission['name']} بلا ترجمة عربية.");
                }
            }
        }

        $installmentGroup = collect($modules->get('sales')['groups'])->firstWhere('key', 'installment');
        $collectPerm      = collect($installmentGroup['permissions'])->firstWhere('action', 'collect');
        $this->assertSame('تحصيل قسط', $collectPerm['action_display']);
    }

    private function paymentPayload(array $overrides = []): array
    {
        return array_merge([
            'voucher_type'    => 'payment',
            'account_id'      => $this->expenseAccount->id,
            'sub_ledger_type' => 'expense',
            'sub_ledger_id'   => $this->expense->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 100,
            'voucher_date'    => now()->toDateString(),
            'notes'           => 'اختبار صرف',
        ], $overrides);
    }

    private function receiptPayload(array $overrides = []): array
    {
        return array_merge([
            'voucher_type'    => 'receipt',
            'account_id'      => $this->customerAccount->id,
            'sub_ledger_type' => 'customer',
            'sub_ledger_id'   => $this->customer->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 200,
            'voucher_date'    => now()->toDateString(),
            'notes'           => 'اختبار قبض',
        ], $overrides);
    }
}
