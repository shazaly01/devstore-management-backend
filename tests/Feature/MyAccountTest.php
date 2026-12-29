<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Employee;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Treasury;
use App\Models\User;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MyAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Treasury $treasury;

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

        $this->treasury = Treasury::create([
            'name'            => 'خزينة رئيسية',
            'account_id'      => Account::where('code', Account::CODE_TREASURY)->value('id'),
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => true,
        ]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Super Admin');

        Sanctum::actingAs($this->admin, ['*']);
    }

    public function test_linked_user_sees_only_own_statement_even_when_passing_another_employee_id(): void
    {
        $ahmed = $this->createEmployee('أحمد', 1000);
        $sara = $this->createEmployee('سارة', 5000);
        $this->payAdvance($ahmed, 200);
        $this->payAdvance($sara, 900);

        // مستخدم بلا أي صلاحية: الربط وحده يكفي لرؤية حسابه
        $user = User::factory()->create(['employee_id' => $ahmed->id]);
        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson("/api/my-account/statement?employee_id={$sara->id}&employee={$sara->id}")
            ->assertOk()
            ->assertJsonPath('data.employee.name', 'أحمد');

        $this->assertCount(1, $response->json('data.lines'));
        $this->assertSame(-200.0, (float) $response->json('data.summary.current_balance'));
        $this->assertSame(800.0, (float) $response->json('data.employee.expected_balance'));
        $this->assertStringNotContainsString('سارة', json_encode($response->json(), JSON_UNESCAPED_UNICODE));

        // الربط لا يفتح شاشة الموظفين ولا كشف أي موظف عبر المسار الإداري
        $this->getJson('/api/employees')->assertForbidden();
        $this->getJson("/api/employees/{$sara->id}")->assertForbidden();
        $this->getJson("/api/employees/{$sara->id}/statement")->assertForbidden();
        $this->getJson("/api/employees/{$ahmed->id}/statement")->assertForbidden();
    }

    public function test_my_account_matches_admin_statement_and_hides_administrative_fields(): void
    {
        $employee = $this->createEmployee('أحمد', 1000);
        $employee->update(['notes' => 'ملاحظة إدارية سرية', 'national_id' => '12345']);
        $this->payAdvance($employee, 300);

        $adminView = $this->getJson("/api/employees/{$employee->id}/statement")->assertOk();

        Sanctum::actingAs(User::factory()->create(['employee_id' => $employee->id]), ['*']);
        $ownView = $this->getJson('/api/my-account/statement')->assertOk();

        foreach (['summary', 'lines', 'pending_purchases'] as $section) {
            $this->assertSame($adminView->json("data.{$section}"), $ownView->json("data.{$section}"));
        }

        foreach (['notes', 'national_id', 'account', 'account_id'] as $field) {
            $this->assertArrayNotHasKey($field, $ownView->json('data.employee'));
        }
    }

    public function test_period_filter_is_applied_and_validated(): void
    {
        $employee = $this->createEmployee('أحمد', 1000);
        $this->payAdvance($employee, 300);

        Sanctum::actingAs(User::factory()->create(['employee_id' => $employee->id]), ['*']);

        $tomorrow = now()->addDay()->toDateString();
        $response = $this->getJson("/api/my-account/statement?from_date={$tomorrow}")->assertOk();
        $this->assertCount(0, $response->json('data.lines'));
        $this->assertSame(-300.0, (float) $response->json('data.summary.previous_balance'));

        $this->getJson("/api/my-account/statement?from_date={$tomorrow}&to_date=" . now()->toDateString())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to_date');
    }

    public function test_unlinked_user_and_guest_are_rejected(): void
    {
        // حتى المدير لا يملك «حسابي» ما لم يُربط بموظف
        $this->getJson('/api/my-account/statement')
            ->assertForbidden()
            ->assertJsonPath('code', 'employee_not_linked');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/my-account/statement')->assertUnauthorized();
    }

    public function test_inactive_employee_still_sees_own_account(): void
    {
        $employee = $this->createEmployee('أحمد', 1000);
        $this->payAdvance($employee, 100);
        $employee->update(['is_active' => false]);

        Sanctum::actingAs(User::factory()->create(['employee_id' => $employee->id]), ['*']);

        $response = $this->getJson('/api/my-account/statement')->assertOk();
        $this->assertFalse($response->json('data.employee.is_active'));
        $this->assertCount(1, $response->json('data.lines'));
    }

    public function test_user_can_be_linked_and_unlinked_and_employee_is_limited_to_one_user(): void
    {
        $employee = $this->createEmployee('أحمد', 1000);

        $created = $this->postJson('/api/users', $this->userPayload('first', ['employee_id' => $employee->id]))
            ->assertSuccessful();
        $this->assertSame($employee->id, $created->json('data.employee_id'));
        // بيانات المستخدم تعرض اسم الموظف فقط دون راتبه أو رصيده
        $this->assertSame(['id' => $employee->id, 'name' => 'أحمد'], $created->json('data.employee'));

        $this->postJson('/api/users', $this->userPayload('second', ['employee_id' => $employee->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee_id');

        $userId = $created->json('data.id');
        $update = $this->userPayload('first');
        unset($update['password'], $update['password_confirmation']);

        // عدم إرسال الحقل (واجهة قديمة) يُبقي الربط كما هو، وحفظ نفس الربط لا يُعد تكراراً
        $this->putJson("/api/users/{$userId}", $update)->assertOk();
        $this->assertSame($employee->id, User::find($userId)->employee_id);
        $this->putJson("/api/users/{$userId}", $update + ['employee_id' => $employee->id])->assertOk();

        $this->putJson("/api/users/{$userId}", $update + ['employee_id' => null])->assertOk();
        $this->assertNull(User::find($userId)->employee_id);
    }

    public function test_employee_can_be_relinked_after_its_user_is_deleted(): void
    {
        $employee = $this->createEmployee('أحمد', 1000);
        User::factory()->create(['employee_id' => $employee->id])->delete();

        $this->postJson('/api/users', $this->userPayload('replacement', ['employee_id' => $employee->id]))
            ->assertSuccessful();
    }

    public function test_deleting_employee_unlinks_user_and_user_stays_editable(): void
    {
        $employee = $this->createEmployee('مؤقت', 100);
        $user = User::factory()->create(['employee_id' => $employee->id]);

        $this->deleteJson("/api/employees/{$employee->id}")->assertOk();
        $this->assertNull($user->fresh()->employee_id);

        $update = $this->userPayload('edited', ['employee_id' => $user->fresh()->employee_id]);
        unset($update['password'], $update['password_confirmation']);
        $this->putJson("/api/users/{$user->id}", $update)->assertOk();

        Sanctum::actingAs($user->fresh(), ['*']);
        $this->getJson('/api/my-account/statement')->assertForbidden();
    }

    public function test_employee_opens_only_own_purchase_invoice_without_sales_permission(): void
    {
        $ahmed = $this->createEmployee('أحمد', 1000);
        $sara = $this->createEmployee('سارة', 1000);
        $ownSale = $this->createPurchase($ahmed);
        $otherSale = $this->createPurchase($sara);
        $draft = $this->createPurchase($ahmed, ['status' => Sale::STATUS_DRAFT]);

        // حذف الصنف لاحقاً لا يُخفي اسمه من الفاتورة القديمة
        $item = $ownSale->items()->first()->item;
        $item->delete();

        Sanctum::actingAs(User::factory()->create(['employee_id' => $ahmed->id]), ['*']);

        $response = $this->getJson("/api/my-account/purchases/{$ownSale->id}")
            ->assertOk()
            ->assertJsonPath('data.invoice_number', $ownSale->invoice_number)
            ->assertJsonPath('data.items.0.item_name', $item->name);

        $this->assertSame(350.0, (float) $response->json('data.grand_total'));
        $this->assertNotSame('', $response->json('data.items.0.unit_name'));
        // لا يظهر للموظف أي حقل إداري (ملاحظات، عمولات، خزينة)
        $this->assertEqualsCanonicalizing(
            ['id', 'invoice_number', 'invoice_type', 'invoice_date', 'subtotal', 'discount_amount', 'tax_amount', 'grand_total', 'items'],
            array_keys($response->json('data'))
        );

        // فاتورة موظف آخر، والمسودة، والرقم غير الموجود: نفس الرد
        foreach ([$otherSale->id, $draft->id, 999999] as $saleId) {
            $this->getJson("/api/my-account/purchases/{$saleId}")->assertNotFound();
        }

        // نافذة الفاتورة لا تفتح فواتير المبيعات ولا المسار الإداري
        $this->getJson("/api/sales/{$ownSale->id}")->assertForbidden();
        $this->getJson("/api/employees/{$ahmed->id}/purchases/{$ownSale->id}")->assertForbidden();
    }

    public function test_employee_without_purchases_customer_cannot_open_any_invoice(): void
    {
        $employee = $this->createEmployee('أحمد', 1000);
        $customerSale = Sale::factory()->create();

        Sanctum::actingAs(User::factory()->create(['employee_id' => $employee->id]), ['*']);
        $this->getJson("/api/my-account/purchases/{$customerSale->id}")->assertNotFound();

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->getJson("/api/my-account/purchases/{$customerSale->id}")
            ->assertForbidden()
            ->assertJsonPath('code', 'employee_not_linked');
    }

    public function test_manager_opens_employee_purchase_invoice_with_employee_view_only(): void
    {
        $ahmed = $this->createEmployee('أحمد', 1000);
        $sara = $this->createEmployee('سارة', 1000);
        $sale = $this->createPurchase($ahmed);
        $this->createPurchase($sara);

        $manager = User::factory()->create();
        $manager->givePermissionTo('employee.view');
        Sanctum::actingAs($manager, ['*']);

        $this->getJson("/api/employees/{$ahmed->id}/purchases/{$sale->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $sale->id);
        // الفاتورة لا تُعرض تحت موظف آخر
        $this->getJson("/api/employees/{$sara->id}/purchases/{$sale->id}")->assertNotFound();
    }

    /**
     * فاتورة آجلة بصنف واحد على العميل المرتبط بالموظف (يُنشأ العميل عند أول شراء)
     */
    private function createPurchase(Employee $employee, array $overrides = []): Sale
    {
        if (!$employee->customer_id) {
            $this->putJson("/api/employees/{$employee->id}", ['name' => $employee->name, 'create_customer' => true])
                ->assertOk();
            $employee->refresh();
        }

        $sale = Sale::factory()->create(array_merge([
            'customer_id'  => $employee->customer_id,
            'payment_type' => 'credit',
            'subtotal'     => 350,
            'tax_amount'   => 0,
            'grand_total'  => 350,
            'notes'        => 'ملاحظة داخلية',
        ], $overrides));

        SaleItem::factory()->create([
            'sale_id' => $sale->id, 'quantity' => 1, 'unit_price' => 350, 'subtotal' => 350, 'grand_total' => 350,
        ]);

        return $sale;
    }

    private function createEmployee(string $name, float $salary): Employee
    {
        $response = $this->postJson('/api/employees', [
            'name'         => $name,
            'basic_salary' => $salary,
        ])->assertCreated();

        return Employee::findOrFail($response->json('data.id'));
    }

    private function payAdvance(Employee $employee, float $amount): void
    {
        $this->postJson('/api/payroll-runs/pay', [
            'payment_method' => 'cash',
            'treasury_id'    => $this->treasury->id,
            'voucher_date'   => now()->toDateString(),
            'items'          => [['employee_id' => $employee->id, 'amount' => $amount]],
        ])->assertCreated();
    }

    private function userPayload(string $username, array $overrides = []): array
    {
        return array_merge([
            'full_name'             => 'مستخدم ' . $username,
            'username'              => $username,
            'password'              => 'Password123!',
            'password_confirmation' => 'Password123!',
            'roles'                 => ['Data Entry'],
            'type'                  => 'regular',
        ], $overrides);
    }
}
