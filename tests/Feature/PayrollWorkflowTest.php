<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PayrollRun;
use App\Models\PriceList;
use App\Models\Treasury;
use App\Models\User;
use App\Models\Voucher;
use App\Services\JournalEntryService;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PayrollWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Account $treasuryAccount;
    private Treasury $treasury;
    private User $admin;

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

        $this->treasuryAccount = Account::where('code', Account::CODE_TREASURY)->firstOrFail();

        $this->treasury = Treasury::create([
            'name'            => 'خزينة رئيسية',
            'account_id'      => $this->treasuryAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => true,
        ]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Super Admin');

        Sanctum::actingAs($this->admin, ['*']);
    }

    public function test_employee_is_linked_to_payroll_aggregate_account_with_signed_opening_balance(): void
    {
        $payrollAccount = Account::where('code', Account::CODE_EMPLOYEE_PAYROLL)->firstOrFail();
        $accountsBefore = Account::count();

        $owed = $this->postJson('/api/employees', [
            'name'                 => 'موظف له رصيد',
            'basic_salary'         => 1000,
            'opening_balance'      => 250,
            'opening_balance_side' => 'credit',
        ])->assertCreated();

        $this->assertSame($payrollAccount->id, $owed->json('data.account_id'));
        $this->assertSame(250.0, (float) $owed->json('data.current_balance'));
        $this->assertSame('credit', $owed->json('data.balance_status'));
        $this->assertSame($accountsBefore, Account::count(), 'لا يجب إنشاء حساب فرعي جديد لكل موظف');

        $advance = $this->postJson('/api/employees', [
            'name'                 => 'موظف عليه سلفة',
            'basic_salary'         => 800,
            'opening_balance'      => 100,
            'opening_balance_side' => 'debit',
        ])->assertCreated();

        $this->assertSame(-100.0, (float) $advance->json('data.current_balance'));
        $this->assertSame('debit', $advance->json('data.balance_status'));
        $this->assertSame('debit', $advance->json('data.opening_balance_side'));
    }

    public function test_full_cycle_advance_payroll_run_bulk_pay_and_statement(): void
    {
        $employee = $this->createEmployee('أحمد', 1000);

        // 1. سلفة 300 قبل الترحيل => عليه 300
        $this->postJson('/api/vouchers', $this->voucherPayload($employee, 'payment', 300, 'سلفة'))->assertCreated();
        $this->assertSame(-300.0, (float) $employee->fresh()->current_balance);

        // 2. معاينة الشهر => الصافي 700
        $preview = $this->getJson('/api/payroll-runs/preview?period=2026-12')->assertOk();
        $this->assertFalse($preview->json('data.already_posted'));
        $this->assertSame(700.0, (float) $preview->json('data.employees.0.net_after_run'));

        // 3. الترحيل => له 700
        $this->postJson('/api/payroll-runs', $this->runPayload([[$employee, 1000]]))->assertCreated();
        $this->assertSame(700.0, (float) $employee->fresh()->current_balance);

        $expenseAccount = Account::where('code', Account::CODE_EMPLOYEE_EXPENSES)->firstOrFail();
        $this->assertSame(1000.0, (float) $expenseAccount->fresh()->current_balance);

        // 4. صرف جماعي 700 => مسدد
        $this->postJson('/api/payroll-runs/pay', [
            'payment_method' => 'cash',
            'treasury_id'    => $this->treasury->id,
            'voucher_date'   => now()->toDateString(),
            'items'          => [['employee_id' => $employee->id, 'amount' => 700]],
        ])->assertCreated()->assertJsonPath('data.vouchers_count', 1);

        $this->assertSame(0.0, (float) $employee->fresh()->current_balance);
        $this->assertSame(-1000.0, (float) $this->treasury->fresh()->current_balance);

        // 5. كشف الحساب: سلفة، راتب، صرف راتب، بالرصيد التراكمي
        $statement = $this->getJson("/api/employees/{$employee->id}/statement")->assertOk();
        $lines = $statement->json('data.lines');

        $this->assertCount(3, $lines);
        $this->assertSame(['payment', 'salary', 'payment'], array_column($lines, 'kind'));
        $this->assertSame('راتب شهر 12/2026', $lines[1]['description']);
        $this->assertSame([-300.0, 700.0, 0.0], array_map('floatval', array_column($lines, 'balance')));
        $this->assertSame(1000.0, (float) $statement->json('data.summary.total_credit'));
        $this->assertSame(1000.0, (float) $statement->json('data.summary.total_debit'));
        $this->assertSame(0.0, (float) $statement->json('data.summary.closing_balance'));
    }

    public function test_receipt_voucher_recovers_advance(): void
    {
        $employee = $this->createEmployee('سعيد', 500);

        $this->postJson('/api/vouchers', $this->voucherPayload($employee, 'payment', 200, 'سلفة'))->assertCreated();
        $this->postJson('/api/vouchers', $this->voucherPayload($employee, 'receipt', 150, 'استرداد'))->assertCreated();

        $this->assertSame(-50.0, (float) $employee->fresh()->current_balance);
    }

    public function test_period_cannot_be_posted_twice_but_can_be_reposted_after_cancel(): void
    {
        $employee = $this->createEmployee('خالد', 900);

        $first = $this->postJson('/api/payroll-runs', $this->runPayload([[$employee, 900]]))->assertCreated();
        $this->postJson('/api/payroll-runs', $this->runPayload([[$employee, 900]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period');

        // إلغاء الترحيل يعكس الأثر بالكامل
        $this->deleteJson('/api/payroll-runs/' . $first->json('data.id'))->assertOk();
        $this->assertSame(0.0, (float) $employee->fresh()->current_balance);
        $this->assertSoftDeleted('payroll_runs', ['id' => $first->json('data.id')]);

        // إعادة ترحيل الشهر نفسه بمبلغ مختلف
        $this->postJson('/api/payroll-runs', $this->runPayload([[$employee, 850]]))->assertCreated();
        $this->assertSame(850.0, (float) $employee->fresh()->current_balance);
        $this->assertSame(1, PayrollRun::count());
    }

    public function test_zero_lines_are_skipped_and_zero_total_is_rejected(): void
    {
        $paid = $this->createEmployee('موظف أول', 1000);
        $skipped = $this->createEmployee('موظف ثانٍ', 1000);

        $this->postJson('/api/payroll-runs', $this->runPayload([[$paid, 0], [$skipped, 0]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lines');

        $run = $this->postJson('/api/payroll-runs', $this->runPayload([[$paid, 600], [$skipped, 0]]))->assertCreated();

        $this->assertCount(1, $run->json('data.lines'));
        $this->assertSame(0.0, (float) $skipped->fresh()->current_balance);
    }

    public function test_payroll_expense_is_split_per_employee_cost_center(): void
    {
        $branchA = CostCenter::create(['code' => 'CC-A', 'name' => 'فرع أ', 'is_active' => true]);
        $branchB = CostCenter::create(['code' => 'CC-B', 'name' => 'فرع ب', 'is_active' => true]);

        // مع وجود مراكز نشطة يصبح فرع الموظف إلزامياً
        $this->postJson('/api/employees', ['name' => 'بلا فرع', 'basic_salary' => 100])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cost_center_id');

        $a1 = $this->createEmployee('أ1', 1000, $branchA->id);
        $a2 = $this->createEmployee('أ2', 500, $branchA->id);
        $b1 = $this->createEmployee('ب1', 700, $branchB->id);

        $run = $this->postJson('/api/payroll-runs', $this->runPayload([[$a1, 1000], [$a2, 500], [$b1, 700]]))->assertCreated();

        $expenseAccount = Account::where('code', Account::CODE_EMPLOYEE_EXPENSES)->firstOrFail();
        $expenseLines = JournalEntryLine::where('journal_entry_id', $run->json('data.journal_entry_id'))
            ->where('account_id', $expenseAccount->id)
            ->get()
            ->keyBy('cost_center_id');

        $this->assertCount(2, $expenseLines);
        $this->assertSame(1500.0, (float) $expenseLines[$branchA->id]->debit);
        $this->assertSame(700.0, (float) $expenseLines[$branchB->id]->debit);
    }

    public function test_payroll_journal_entry_cannot_be_edited_or_deleted_from_journal_screen(): void
    {
        $employee = $this->createEmployee('محمود', 1000);
        $run = $this->postJson('/api/payroll-runs', $this->runPayload([[$employee, 1000]]))->assertCreated();

        $entryId = $run->json('data.journal_entry_id');

        $this->deleteJson("/api/journal-entries/{$entryId}")->assertUnprocessable();
        $this->assertNotNull(JournalEntry::find($entryId));
        $this->assertSame(1000.0, (float) $employee->fresh()->current_balance);
    }

    public function test_employee_with_movements_cannot_be_deleted(): void
    {
        $employee = $this->createEmployee('حسن', 1000);
        $this->postJson('/api/vouchers', $this->voucherPayload($employee, 'payment', 100, 'سلفة'))->assertCreated();

        $this->deleteJson("/api/employees/{$employee->id}")->assertUnprocessable();
        $this->assertNotSoftDeleted('employees', ['id' => $employee->id]);

        $clean = $this->createEmployee('جديد', 100);
        $this->deleteJson("/api/employees/{$clean->id}")->assertOk();
        $this->assertSoftDeleted('employees', ['id' => $clean->id]);
    }

    public function test_payroll_requires_payroll_permission(): void
    {
        $clerk = User::factory()->create();
        $clerk->givePermissionTo(['employee.view', 'employee.create']);
        Sanctum::actingAs($clerk, ['*']);

        $this->getJson('/api/payroll-runs/preview?period=2026-12')->assertForbidden();
        $this->getJson('/api/payroll-runs')->assertForbidden();
    }

    public function test_employee_can_get_auto_created_purchases_customer_with_price_list(): void
    {
        $priceList = PriceList::create(['name' => 'أسعار الموظفين']);

        $response = $this->postJson('/api/employees', [
            'name'                   => 'ياسر',
            'basic_salary'           => 1000,
            'create_customer'        => true,
            'customer_price_list_id' => $priceList->id,
        ])->assertCreated();

        $customer = Customer::findOrFail($response->json('data.customer_id'));
        $this->assertSame('ياسر (موظف)', $customer->name);
        $this->assertSame($priceList->id, (int) $customer->price_list_id);
        $this->assertSame($customer->id, $response->json('data.customer.id'));

        // تكرار create_customer في التعديل لا يُنشئ عميلاً ثانياً
        $employeeId = $response->json('data.id');
        $this->putJson("/api/employees/{$employeeId}", ['name' => 'ياسر', 'create_customer' => true])->assertOk();
        $this->assertSame(1, Customer::count());

        // فك الربط
        $this->putJson("/api/employees/{$employeeId}", ['name' => 'ياسر', 'customer_id' => null])->assertOk();
        $this->assertNull(Employee::find($employeeId)->customer_id);
    }

    public function test_purchases_are_deducted_on_payroll_run_and_restored_on_cancel(): void
    {
        $employee = $this->createEmployee('عمر', 1000);
        $customer = $this->linkCustomer($employee);
        $this->postCustomerPurchase($customer, 300, now()->toDateString());

        $preview = $this->getJson('/api/payroll-runs/preview?period=2026-12&run_date=' . now()->toDateString())->assertOk();
        $this->assertSame(300.0, (float) $preview->json('data.employees.0.purchases_due'));
        $this->assertSame(700.0, (float) $preview->json('data.employees.0.net_after_run'));
        $this->assertSame(300.0, (float) $preview->json('data.total_purchases'));

        $run = $this->postJson('/api/payroll-runs', $this->runPayload([[$employee, 1000]]))->assertCreated();

        $this->assertSame(300.0, (float) $run->json('data.lines.0.purchases_deduction'));
        $this->assertSame(700.0, (float) $run->json('data.lines.0.net_amount'));
        $this->assertSame(300.0, (float) $run->json('data.total_purchases_deduction'));
        $this->assertSame(700.0, (float) $employee->fresh()->current_balance);
        $this->assertSame(0.0, (float) $customer->fresh()->current_balance);

        // معاينة شهر مرحّل: الصافي هو الرصيد الحالي دون إضافة الراتب مرة ثانية
        $postedPreview = $this->getJson('/api/payroll-runs/preview?period=2026-12&run_date=' . now()->toDateString())->assertOk();
        $this->assertTrue($postedPreview->json('data.already_posted'));
        $this->assertSame(700.0, (float) $postedPreview->json('data.employees.0.net_after_run'));

        $entryLines =JournalEntryLine::where('journal_entry_id', $run->json('data.journal_entry_id'))->get();
        $this->assertSame(round((float) $entryLines->sum('debit'), 2), round((float) $entryLines->sum('credit'), 2));

        // إلغاء الترحيل يعيد المشتريات على العميل ويصفّر الموظف
        $this->deleteJson('/api/payroll-runs/' . $run->json('data.id'))->assertOk();
        $this->assertSame(300.0, (float) $customer->fresh()->current_balance);
        $this->assertSame(0.0, (float) $employee->fresh()->current_balance);
    }

    public function test_posted_month_preview_shows_posted_amounts_even_for_deactivated_or_deleted_employees(): void
    {
        $accountant = $this->createEmployee('المحاسب', 2000);
        $doctor = $this->createEmployee('الطبيب', 1000);

        // قبل الترحيل: الراتب الأساسي ولا يوجد مبلغ مرحّل
        $preview = $this->getJson('/api/payroll-runs/preview?period=2026-12')->assertOk();
        $this->assertNull($preview->json('data.employees.0.posted_amount'));
        $this->assertSame(3000.0, (float) $preview->json('data.total_salaries'));

        // ترحيل المحاسب بأقل من راتبه الأساسي، ثم إيقافه وحذف الطبيب وإضافة موظف جديد
        $run = $this->postJson('/api/payroll-runs', $this->runPayload([[$accountant, 1250], [$doctor, 1000]]))->assertCreated();
        $accountant->update(['is_active' => false]);
        $doctor->delete();
        $newEmployee = $this->createEmployee('موظف جديد', 500);

        // الشهر المرحّل ثابت: موظفوه ومبالغه كما رُحّلت دون الموظف المضاف بعده
        $posted = $this->getJson('/api/payroll-runs/preview?period=2026-12')->assertOk();
        $this->assertTrue($posted->json('data.already_posted'));
        $this->assertEquals(
            [$accountant->id => 1250, $doctor->id => 1000],
            collect($posted->json('data.employees'))->pluck('posted_amount', 'employee_id')->all()
        );
        $this->assertSame(2250.0, (float) $posted->json('data.total_salaries'));

        // الشهر التالي والشهر بعد إلغاء ترحيله: الموظفون النشطون فقط برواتبهم الأساسية
        $this->deleteJson('/api/payroll-runs/' . $run->json('data.id'))->assertOk();
        foreach (['2027-01', '2026-12'] as $period) {
            $open = $this->getJson("/api/payroll-runs/preview?period={$period}")->assertOk();
            $this->assertFalse($open->json('data.already_posted'));
            $this->assertSame([$newEmployee->id], collect($open->json('data.employees'))->pluck('employee_id')->all());
            $this->assertSame(500.0, (float) $open->json('data.total_salaries'));
        }
    }

    public function test_purchases_after_run_date_are_not_deducted(): void
    {
        $employee = $this->createEmployee('مازن', 1000);
        $customer = $this->linkCustomer($employee);

        $runDate = now()->subDays(2)->toDateString();
        $this->postCustomerPurchase($customer, 200, now()->subDays(3)->toDateString());
        $this->postCustomerPurchase($customer, 50, now()->subDay()->toDateString());

        $payload = $this->runPayload([[$employee, 1000]]);
        $payload['run_date'] = $runDate;

        $run = $this->postJson('/api/payroll-runs', $payload)->assertCreated();

        $this->assertSame(200.0, (float) $run->json('data.lines.0.purchases_deduction'));
        $this->assertSame(50.0, (float) $customer->fresh()->current_balance);
        $this->assertSame(800.0, (float) $employee->fresh()->current_balance);
    }

    public function test_zero_salary_employee_with_purchases_is_still_deducted(): void
    {
        $employee = $this->createEmployee('نادر', 0);
        $customer = $this->linkCustomer($employee);
        $this->postCustomerPurchase($customer, 200, now()->toDateString());

        $run = $this->postJson('/api/payroll-runs', $this->runPayload([[$employee, 0]]))->assertCreated();

        $this->assertCount(1, $run->json('data.lines'));
        $this->assertSame(-200.0, (float) $employee->fresh()->current_balance);
        $this->assertSame(0.0, (float) $customer->fresh()->current_balance);
    }

    public function test_customer_cannot_be_linked_twice_or_deleted_while_linked(): void
    {
        $first = $this->createEmployee('الأول', 500);
        $customer = $this->linkCustomer($first);
        $second = $this->createEmployee('الثاني', 500);

        $this->putJson("/api/employees/{$second->id}", ['name' => 'الثاني', 'customer_id' => $customer->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('customer_id');

        $this->deleteJson("/api/customers/{$customer->id}")->assertUnprocessable();
        $this->assertNotSoftDeleted('customers', ['id' => $customer->id]);
    }

    public function test_pending_purchases_are_visible_before_payroll_and_reset_after_deduction(): void
    {
        $employee = $this->createEmployee('سامي', 1000);
        $customer = $this->linkCustomer($employee);

        $this->postCustomerPurchase($customer, 300, now()->subDays(3)->toDateString());
        $this->postCustomerPurchase($customer, -50, now()->subDays(3)->toDateString()); // مرتجع / سداد

        // قبل الترحيل: رصيد الموظف لا يتغير، والمشتريات ظاهرة للعرض فقط
        $statement = $this->getJson("/api/employees/{$employee->id}/statement")->assertOk();
        $this->assertSame(0.0, (float) $statement->json('data.summary.current_balance'));
        $this->assertCount(0, $statement->json('data.lines'));
        $this->assertNull($statement->json('data.pending_purchases.since_date'));
        $this->assertSame(0.0, (float) $statement->json('data.pending_purchases.carried_balance'));
        $this->assertCount(2, $statement->json('data.pending_purchases.lines'));
        $this->assertSame([300.0, 250.0], array_map('floatval', array_column($statement->json('data.pending_purchases.lines'), 'balance')));
        $this->assertSame(250.0, (float) $statement->json('data.pending_purchases.pending_amount'));

        $list = $this->getJson('/api/employees')->assertOk();
        $this->assertSame(250.0, (float) $list->json('data.0.pending_purchases'));
        $this->assertSame(1000.0, (float) $list->json('data.0.salary_due'));
        $this->assertSame(750.0, (float) $list->json('data.0.expected_balance'));

        // ترحيل بتاريخ قبل يومين ثم مشتريات بعده: لا يبقى في القسم إلا ما بعد الخصم
        $runDate = now()->subDays(2)->toDateString();
        $payload = $this->runPayload([[$employee, 1000]]);
        $payload['run_date'] = $runDate;
        $payload['period'] = now()->format('Y-m');
        $this->postJson('/api/payroll-runs', $payload)->assertCreated();
        $this->postCustomerPurchase($customer, 40, now()->subDay()->toDateString());

        // بعد ترحيل الشهر: الراتب أصبح ضمن الرصيد (750) فلا يُحسب مرتين، والباقي له 750 − 40
        $posted = $this->getJson('/api/employees')->assertOk();
        $this->assertSame(0.0, (float) $posted->json('data.0.salary_due'));
        $this->assertSame(710.0, (float) $posted->json('data.0.expected_balance'));

        $after = $this->getJson("/api/employees/{$employee->id}/statement")->assertOk();
        $this->assertSame($runDate, $after->json('data.pending_purchases.since_date'));
        $this->assertSame(0.0, (float) $after->json('data.pending_purchases.carried_balance'));
        $this->assertCount(1, $after->json('data.pending_purchases.lines'));
        $this->assertSame(40.0, (float) $after->json('data.pending_purchases.pending_amount'));
        $this->assertSame('purchases', $after->json('data.lines.1.kind'));
    }

    public function test_sales_customer_lookup_exposes_active_employee_name_only(): void
    {
        $employee = $this->createEmployee('أحمد', 1000);
        $customer = $this->linkCustomer($employee);
        $regular = Customer::create([
            'name'            => 'عميل عادي',
            'account_id'      => Account::where('code', Account::CODE_CUSTOMERS)->value('id'),
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $rows = collect($this->getJson('/api/lookups/customers')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('أحمد', $rows[$customer->id]['employee_name']);
        $this->assertNull($rows[$regular->id]['employee_name']);
        $this->assertArrayNotHasKey('current_balance', $rows[$customer->id]);

        // الموظف غير النشط لا يدخل ترحيل الرواتب، فلا تظهر رسالة الخصم من راتبه
        $employee->update(['is_active' => false]);
        $rows = collect($this->getJson('/api/lookups/customers')->assertOk()->json('data'))->keyBy('id');
        $this->assertNull($rows[$customer->id]['employee_name']);
    }

    private function linkCustomer(Employee $employee): Customer
    {
        $response = $this->putJson("/api/employees/{$employee->id}", [
            'name'            => $employee->name,
            'create_customer' => true,
        ])->assertOk();

        return Customer::findOrFail($response->json('data.customer_id'));
    }

    /**
     * محاكاة بيع آجل للموظف: مدين العميل المرتبط / دائن الخزينة (الطرف المقابل لا يؤثر على منطق الخصم).
     * المبلغ السالب يحاكي مرتجعاً أو سداداً: دائن العميل / مدين الخزينة.
     */
    private function postCustomerPurchase(Customer $customer, float $amount, string $date): void
    {
        if ($amount < 0) {
            $this->postCustomerCredit($customer, abs($amount), $date);

            return;
        }

        app(JournalEntryService::class)->createEntry([
            'entry_date' => $date,
            'type'       => 'journal',
            'notes'      => 'مشتريات موظف',
            'user_id'    => $this->admin->id,
            'lines'      => [
                [
                    'account_id'      => Account::where('code', Account::CODE_CUSTOMERS)->value('id'),
                    'debit'           => $amount,
                    'credit'          => 0,
                    'sub_ledger_type' => Customer::class,
                    'sub_ledger_id'   => $customer->id,
                ],
                [
                    'account_id'      => $this->treasuryAccount->id,
                    'debit'           => 0,
                    'credit'          => $amount,
                    'sub_ledger_type' => Treasury::class,
                    'sub_ledger_id'   => $this->treasury->id,
                ],
            ],
        ]);
    }

    private function postCustomerCredit(Customer $customer, float $amount, string $date): void
    {
        app(JournalEntryService::class)->createEntry([
            'entry_date' => $date,
            'type'       => 'journal',
            'notes'      => 'مرتجع مشتريات موظف',
            'user_id'    => $this->admin->id,
            'lines'      => [
                [
                    'account_id'      => $this->treasuryAccount->id,
                    'debit'           => $amount,
                    'credit'          => 0,
                    'sub_ledger_type' => Treasury::class,
                    'sub_ledger_id'   => $this->treasury->id,
                ],
                [
                    'account_id'      => Account::where('code', Account::CODE_CUSTOMERS)->value('id'),
                    'debit'           => 0,
                    'credit'          => $amount,
                    'sub_ledger_type' => Customer::class,
                    'sub_ledger_id'   => $customer->id,
                ],
            ],
        ]);
    }

    private function createEmployee(string $name, float $salary, ?int $costCenterId = null): Employee
    {
        $response = $this->postJson('/api/employees', array_filter([
            'name'           => $name,
            'basic_salary'   => $salary,
            'cost_center_id' => $costCenterId,
        ], fn ($v) => $v !== null))->assertCreated();

        return Employee::findOrFail($response->json('data.id'));
    }

    private function runPayload(array $pairs, string $period = '2026-12'): array
    {
        return [
            'period'   => $period,
            'run_date' => now()->toDateString(),
            'lines'    => array_map(fn ($pair) => [
                'employee_id' => $pair[0]->id,
                'amount'      => $pair[1],
            ], $pairs),
        ];
    }

    private function voucherPayload(Employee $employee, string $type, float $amount, string $notes): array
    {
        return [
            'voucher_type'    => $type,
            'status'          => Voucher::STATUS_CONFIRMED,
            'sub_ledger_type' => 'employee',
            'sub_ledger_id'   => $employee->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => $amount,
            'voucher_date'    => now()->toDateString(),
            'notes'           => $notes,
        ];
    }
}
