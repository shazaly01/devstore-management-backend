<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Treasury;
use App\Models\User;
use App\Models\Voucher;
use App\Services\LicenseService;
use App\Services\SalesRepresentativeStatementService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class VoucherWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Account $expenseAccount;
    private Account $customerAccount;
    private Account $treasuryAccount;
    private Expense $expense;
    private Customer $customer;
    private Treasury $treasury;
    private User $paymentDraftUser;
    private User $legacyCreateUser;
    private User $confirmerUser;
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
            'name'            => 'مصروف إيجار',
            'account_id'      => $this->expenseAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $this->customer = Customer::create([
            'name'            => 'عميل أقساط',
            'account_id'      => $this->customerAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $draftRole = Role::firstOrCreate(['name' => 'Payment Draft Clerk', 'guard_name' => 'api']);
        $draftRole->syncPermissions(['payment_voucher.view', 'payment_voucher.draft']);
        $this->paymentDraftUser = User::factory()->create();
        $this->paymentDraftUser->assignRole($draftRole);

        $legacyRole = Role::firstOrCreate(['name' => 'Legacy Payment Creator', 'guard_name' => 'api']);
        $legacyRole->syncPermissions(['payment_voucher.view', 'payment_voucher.create']);
        $this->legacyCreateUser = User::factory()->create();
        $this->legacyCreateUser->assignRole($legacyRole);

        $confirmRole = Role::firstOrCreate(['name' => 'Voucher Approver', 'guard_name' => 'api']);
        $confirmRole->syncPermissions([
            'payment_voucher.view', 'payment_voucher.confirm',
            'receipt_voucher.view', 'receipt_voucher.confirm',
            'payment_voucher.update', 'receipt_voucher.update',
        ]);
        $this->confirmerUser = User::factory()->create();
        $this->confirmerUser->assignRole($confirmRole);

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('Super Admin');
    }

    public function test_draft_only_user_workflow_and_confirm_restrictions(): void
    {
        Sanctum::actingAs($this->paymentDraftUser, ['*']);

        // 1. يُسمح بحفظ مسودة صرف بدون أثر محاسبي أو تغيير في الأرصدة
        $createDraft = $this->postJson('/api/vouchers', $this->paymentPayload([
            'status' => Voucher::STATUS_DRAFT,
            'amount' => 300,
        ]))->assertCreated();

        $draftId = $createDraft->json('data.id');
        $this->assertSame(Voucher::STATUS_DRAFT, $createDraft->json('data.status'));
        $this->assertSame('مسودة', $createDraft->json('data.status_lbl'));
        $this->assertNull($createDraft->json('data.journal_entry_id'));
        $this->assertNull($createDraft->json('data.confirmed_by'));
        $this->assertSame(10000.0, (float) $this->treasury->fresh()->current_balance);
        $this->assertSame(0.0, (float) $this->expense->fresh()->current_balance);
        $this->assertSame(0, JournalEntry::count());

        // 2. يُمنع من حفظ سند صرف مؤكد أو ترك الحالة فارغة (التي تعني confirmed افتراضياً)
        $this->postJson('/api/vouchers', $this->paymentPayload(['status' => Voucher::STATUS_CONFIRMED]))->assertForbidden();
        $this->postJson('/api/vouchers', $this->paymentPayload())->assertForbidden();

        // 3. يُمنع من إنشاء مسودة قبض بدون receipt_voucher.draft
        $this->postJson('/api/vouchers', $this->receiptPayload(['status' => Voucher::STATUS_DRAFT]))->assertForbidden();

        // 4. يُسمح له بتعديل المسودة مع بقائها مسودة، ويُمنع من ترقيتها لمؤكدة أو اعتمادها أو حذفها
        $this->putJson("/api/vouchers/{$draftId}", $this->paymentPayload([
            'status' => Voucher::STATUS_DRAFT,
            'amount' => 450,
        ]))->assertOk()->assertJsonPath('data.amount', 450);

        $this->putJson("/api/vouchers/{$draftId}", $this->paymentPayload([
            'status' => Voucher::STATUS_CONFIRMED,
            'amount' => 450,
        ]))->assertForbidden();

        $this->postJson("/api/vouchers/{$draftId}/confirm")->assertForbidden();
        $this->deleteJson("/api/vouchers/{$draftId}")->assertForbidden();

        // 5. صاحب صلاحية الاعتماد يرحّل المسودة وتُنشأ القيود وتتحدث الأرصدة مرة واحدة فقط
        Sanctum::actingAs($this->confirmerUser, ['*']);

        $this->getJson('/api/vouchers?status=draft')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $draftId);

        $confirmed = $this->postJson("/api/vouchers/{$draftId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', Voucher::STATUS_CONFIRMED)
            ->assertJsonPath('data.confirmed_by', $this->confirmerUser->id);

        $this->assertNotNull($confirmed->json('data.journal_entry_id'));
        $this->assertSame(1, JournalEntry::count());
        $this->assertSame(9550.0, (float) $this->treasury->fresh()->current_balance);
        $this->assertSame(450.0, (float) $this->expense->fresh()->current_balance);

        // 6. منع الاعتماد المكرر ومنع إرجاع السند المؤكد إلى مسودة
        $this->postJson("/api/vouchers/{$draftId}/confirm")->assertForbidden();
        $this->putJson("/api/vouchers/{$draftId}", $this->paymentPayload([
            'status' => Voucher::STATUS_DRAFT,
            'amount' => 450,
        ]))->assertUnprocessable();
        $this->assertSame(1, JournalEntry::count());
    }

    public function test_receipt_draft_defers_installment_settlement_and_reports_until_confirmed(): void
    {
        Setting::set('sales_enable_installments', '1');
        Setting::set('sales_enable_representatives', '1');

        $inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();
        $store = Store::create([
            'name'       => 'مخزن رئيسي',
            'account_id' => $inventoryAccount->id,
            'is_active'  => true,
        ]);

        $repAccount = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->firstOrFail();
        $rep = SalesRepresentative::create([
            'code'            => 'REP-01',
            'name'            => 'مندوب اختبار',
            'account_id'      => $repAccount->id,
            'commission_rate' => 5,
            'is_active'       => true,
        ]);

        $sale = Sale::create([
            'invoice_type' => 'sale',
            'status'       => Sale::STATUS_CONFIRMED,
            'store_id'     => $store->id,
            'customer_id'  => $this->customer->id,
            'user_id'      => $this->superAdmin->id,
            'invoice_date' => now()->toDateString(),
            'payment_type' => 'credit',
            'subtotal'     => 500,
            'grand_total'  => 500,
        ]);

        $installment = SaleInstallment::create([
            'sale_id'            => $sale->id,
            'customer_id'        => $this->customer->id,
            'installment_number' => 1,
            'label'              => 'قسط 1',
            'due_date'           => now()->toDateString(),
            'amount'             => 500,
            'paid_amount'        => 0,
            'remaining_amount'   => 500,
            'status'             => 'pending',
        ]);

        Sanctum::actingAs($this->superAdmin, ['*']);

        // إنشاء مسودة سند قبض مع طلب تسوية الأقساط التلقائية ومندوب تحصيل
        $draft = $this->postJson('/api/vouchers', $this->receiptPayload([
            'status'                   => Voucher::STATUS_DRAFT,
            'amount'                   => 500,
            'sales_representative_id'  => $rep->id,
            'auto_settle_installments' => true,
        ]))->assertCreated();

        $draftId = $draft->json('data.id');
        $this->assertTrue($draft->json('data.auto_settle_installments'));
        $this->assertSame(0.0, (float) $installment->fresh()->paid_amount);
        $this->assertSame(0, JournalEntry::count());

        // التأكد من عزل المسودة عن كشف حساب المندوب وتقرير أداء المناديب
        $statementDraft = app(SalesRepresentativeStatementService::class)->buildStatement($rep);
        $this->assertSame(0, $statementDraft['summary']['receipt_vouchers_count']);

        $reportDraft = $this->getJson('/api/reports/sales/representatives-performance')->assertOk();
        $rowDraft = collect($reportDraft->json('data'))->firstWhere('sales_representative_id', $rep->id);
        $this->assertNotNull($rowDraft);
        $this->assertEquals(0, (float) $rowDraft['vouchers_collections']);

        // اعتماد المسودة: الآن يُولَّد القيد وتُسوّى الأقساط وتظهر في الكشف والتقرير
        $this->postJson("/api/vouchers/{$draftId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', Voucher::STATUS_CONFIRMED);

        $this->assertSame(500.0, (float) $installment->fresh()->paid_amount);
        $this->assertSame(1, JournalEntry::count());

        $statementConfirmed = app(SalesRepresentativeStatementService::class)->buildStatement($rep);
        $this->assertSame(1, $statementConfirmed['summary']['receipt_vouchers_count']);

        $reportConfirmed = $this->getJson('/api/reports/sales/representatives-performance')->assertOk();
        $rowConfirmed = collect($reportConfirmed->json('data'))->firstWhere('sales_representative_id', $rep->id);
        $this->assertNotNull($rowConfirmed);
        $this->assertEquals(500.0, (float) $rowConfirmed['vouchers_collections']);
    }

    public function test_legacy_create_user_can_still_post_confirmed_voucher_without_status(): void
    {
        Sanctum::actingAs($this->legacyCreateUser, ['*']);

        $res = $this->postJson('/api/vouchers', $this->paymentPayload(['amount' => 120]))
            ->assertCreated();

        $this->assertSame(Voucher::STATUS_CONFIRMED, $res->json('data.status'));
        $this->assertNotNull($res->json('data.journal_entry_id'));
        $this->assertSame(9880.0, (float) $this->treasury->fresh()->current_balance);
    }

    public function test_voucher_workflow_permissions_migration_and_role_labels(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $migration = require database_path('migrations/2026_12_20_120532_add_voucher_workflow_permissions.php');
        $migration->down();
        $this->assertFalse(Permission::where('guard_name', 'api')->where('name', 'payment_voucher.draft')->exists());

        $migration->up();
        $admin = Role::where('name', 'Admin')->where('guard_name', 'api')->firstOrFail();
        $this->assertTrue($admin->hasPermissionTo('payment_voucher.draft'));
        $this->assertTrue($admin->hasPermissionTo('payment_voucher.confirm'));
        $this->assertTrue($admin->hasPermissionTo('receipt_voucher.draft'));
        $this->assertTrue($admin->hasPermissionTo('receipt_voucher.confirm'));

        Sanctum::actingAs($this->superAdmin, ['*']);
        $matrix = $this->getJson('/api/roles/permissions')->assertOk();
        $modules = collect($matrix->json('modules'))->keyBy('key');
        $this->assertFalse($modules->has('other'));

        $paymentGroup = collect($modules->get('accounting')['groups'])->firstWhere('key', 'payment_voucher');
        $draftPerm = collect($paymentGroup['permissions'])->firstWhere('action', 'draft');
        $confirmPerm = collect($paymentGroup['permissions'])->firstWhere('action', 'confirm');
        $this->assertSame('حفظ كمسودة', $draftPerm['action_display']);
        $this->assertSame('اعتماد نهائي', $confirmPerm['action_display']);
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
            'notes'           => 'اختبار مسودة صرف',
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
            'notes'           => 'اختبار مسودة قبض',
        ], $overrides);
    }
}
