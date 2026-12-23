<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\User;
use App\Services\LicenseService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * اختبارات بوابة المندوب على الجوال: العزل التام لبيانات كل مندوب وحراسة الدخول
 */
class RepPortalTest extends TestCase
{
    use DatabaseTransactions;

    protected Account $customerAccount;
    protected SalesRepresentative $repOne;
    protected SalesRepresentative $repTwo;
    protected Customer $repOneCustomer;
    protected Customer $repOneSecondCustomer;
    protected Customer $repTwoCustomer;
    protected User $repOneUser;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Setting::clearRuntimeCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // عزل الاختبار عن حالة ترخيص بيئة التشغيل (طلبات الكتابة تُحجب في وضع القراءة فقط)
        $this->mock(LicenseService::class, function ($mock) {
            $mock->shouldReceive('getStatus')->andReturn([
                'is_read_only' => false,
                'status'       => 'active',
                'message'      => 'active',
            ]);
            $mock->shouldReceive('ensureActiveLicense')->andReturnNull();
        });

        foreach (['rep_portal.access', 'rep_portal.sale_draft', 'rep_portal.receipt_draft', 'user.create'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'api']);
        }

        Setting::set('sales_enable_representatives', true, 'boolean', 'sales');

        $this->customerAccount = Account::firstOrCreate(
            ['code' => Account::CODE_CUSTOMERS],
            ['name' => 'العملاء', 'type' => 'customer', 'nature' => 'debit', 'opening_balance' => 0, 'current_balance' => 0]
        );
        $repsAccount = Account::firstOrCreate(
            ['code' => Account::CODE_SALES_REPS_LEDGER],
            ['name' => 'ذمم المناديب', 'type' => 'system', 'nature' => 'credit', 'opening_balance' => 0, 'current_balance' => 0]
        );

        $this->repOne = $this->makeRep('بوابة المندوب الأول', $repsAccount->id);
        $this->repTwo = $this->makeRep('بوابة المندوب الثاني', $repsAccount->id);

        $this->repOneCustomer = $this->makeCustomer('صيدلية المندوب الأول', $this->repOne->id, 1500);
        $this->repOneSecondCustomer = $this->makeCustomer('صيدلية ثانية للمندوب الأول', $this->repOne->id, 0);
        $this->repTwoCustomer = $this->makeCustomer('صيدلية المندوب الثاني', $this->repTwo->id, 9000);

        $this->repOneUser = $this->makeUser(['rep_portal.access'], $this->repOne->id);
    }

    public function test_rep_sees_only_his_own_customers(): void
    {
        Sanctum::actingAs($this->repOneUser, ['*']);

        $response = $this->getJson('/api/rep/customers?per_page=50')->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($this->repOneCustomer->id, $ids);
        $this->assertContains($this->repOneSecondCustomer->id, $ids);
        $this->assertNotContains($this->repTwoCustomer->id, $ids);
    }

    public function test_rep_customers_filter_debtors_only(): void
    {
        Sanctum::actingAs($this->repOneUser, ['*']);

        $ids = collect($this->getJson('/api/rep/customers?only_debtors=1')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$this->repOneCustomer->id], $ids);
    }

    public function test_rep_cannot_open_another_reps_customer_or_statement(): void
    {
        Sanctum::actingAs($this->repOneUser, ['*']);

        $this->getJson("/api/rep/customers/{$this->repOneCustomer->id}")
            ->assertOk()
            ->assertJsonPath('data.customer.id', $this->repOneCustomer->id)
            ->assertJsonPath('data.customer.current_balance', 1500);

        $this->getJson("/api/rep/customers/{$this->repTwoCustomer->id}")->assertForbidden();
        $this->getJson("/api/rep/customers/{$this->repTwoCustomer->id}/statement")->assertForbidden();
    }

    public function test_customer_statement_and_rep_summary_and_statement_are_available(): void
    {
        Sanctum::actingAs($this->repOneUser, ['*']);

        $this->getJson("/api/rep/customers/{$this->repOneCustomer->id}/statement?from_date=2026-01-01")
            ->assertOk()
            ->assertJsonStructure(['data' => ['customer', 'summary' => ['opening_balance', 'closing_balance'], 'lines']]);

        $this->getJson('/api/rep/summary')
            ->assertOk()
            ->assertJsonPath('data.representative.id', $this->repOne->id)
            ->assertJsonPath('data.customers.count', 2)
            ->assertJsonPath('data.customers.debtors_count', 1)
            ->assertJsonPath('data.customers.receivables_amount', 1500);

        $this->getJson('/api/rep/statement')
            ->assertOk()
            ->assertJsonStructure(['data' => ['summary' => ['earned_commission', 'total_collected_amount'], 'timeline']]);
    }

    public function test_installment_aware_endpoints_work_when_installments_are_enabled(): void
    {
        Setting::set('sales_enable_installments', true, 'boolean', 'sales');
        Sanctum::actingAs($this->repOneUser, ['*']);

        $this->getJson('/api/rep/summary')
            ->assertOk()
            ->assertJsonPath('data.installments_enabled', true)
            ->assertJsonPath('data.installments.overdue_count', 0);

        $this->getJson('/api/rep/customers?only_overdue=1')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->getJson("/api/rep/customers/{$this->repOneCustomer->id}")
            ->assertOk()
            ->assertJsonPath('data.installments_enabled', true)
            ->assertJsonPath('data.customer.overdue_amount', 0)
            ->assertJsonCount(0, 'data.open_invoices');
    }

    public function test_portal_is_closed_when_representatives_feature_is_disabled(): void
    {
        Setting::set('sales_enable_representatives', false, 'boolean', 'sales');
        Sanctum::actingAs($this->repOneUser, ['*']);

        $this->getJson('/api/rep/summary')
            ->assertForbidden()
            ->assertJsonPath('code', 'rep_portal_disabled');
    }

    public function test_portal_rejects_unlinked_user_and_inactive_rep(): void
    {
        $unlinkedUser = $this->makeUser(['rep_portal.access'], null);
        Sanctum::actingAs($unlinkedUser, ['*']);
        $this->getJson('/api/rep/summary')->assertForbidden()->assertJsonPath('code', 'rep_not_linked');

        $this->repOne->update(['is_active' => false]);
        Sanctum::actingAs($this->repOneUser->fresh(), ['*']);
        $this->getJson('/api/rep/summary')->assertForbidden()->assertJsonPath('code', 'rep_inactive');
    }

    public function test_portal_requires_rep_portal_permission(): void
    {
        $userWithoutPermission = $this->makeUser([], $this->repTwo->id);
        Sanctum::actingAs($userWithoutPermission, ['*']);

        $this->getJson('/api/rep/summary')->assertForbidden();
        $this->getJson('/api/rep/customers')->assertForbidden();
    }

    public function test_one_user_only_can_be_linked_to_a_sales_representative(): void
    {
        $admin = $this->makeUser(['user.create'], null);
        $role = Role::firstOrCreate(['name' => 'rep_portal_test_role', 'guard_name' => 'api']);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/users', [
            'full_name'               => 'مستخدم مكرر للمندوب',
            'username'                => 'dup_rep_' . uniqid(),
            'password'                => 'Password123!',
            'password_confirmation'   => 'Password123!',
            'roles'                   => [$role->name],
            'type'                    => 'regular',
            'sales_representative_id' => $this->repOne->id,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sales_representative_id']);
    }

    protected function makeRep(string $name, int $accountId): SalesRepresentative
    {
        return SalesRepresentative::create([
            'code'            => 'RP-' . uniqid(),
            'name'            => $name,
            'account_id'      => $accountId,
            'commission_rate' => 0,
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => true,
        ]);
    }

    protected function makeCustomer(string $name, int $repId, float $balance): Customer
    {
        return Customer::create([
            'name'                    => $name . ' ' . uniqid(),
            'phone'                   => '09' . random_int(10000000, 99999999),
            'credit_limit'            => 0,
            'account_id'              => $this->customerAccount->id,
            'opening_balance'         => 0,
            'current_balance'         => $balance,
            'sales_representative_id' => $repId,
        ]);
    }

    protected function makeUser(array $permissions, ?int $repId): User
    {
        $role = Role::create(['name' => 'rep_portal_role_' . uniqid(), 'guard_name' => 'api']);
        if (!empty($permissions)) {
            $role->givePermissionTo($permissions);
        }

        $user = User::create([
            'full_name'               => 'مستخدم بوابة ' . uniqid(),
            'username'                => 'rep_portal_' . uniqid(),
            'email'                   => 'rep_portal_' . uniqid() . '@example.test',
            'password'                => 'Password123!',
            'type'                    => 'regular',
            'sales_representative_id' => $repId,
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }
}
