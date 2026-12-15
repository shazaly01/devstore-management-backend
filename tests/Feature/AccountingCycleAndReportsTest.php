<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Bank;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\Treasury;
use App\Models\User;
use App\Services\LicenseService;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountingCycleAndReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Account $treasuryAccount;
    private Account $bankAccount;
    private Account $customerAccount;
    private Account $supplierAccount;
    private Account $inventoryAccount;
    private Account $fixedAssetAccount;
    private Account $accumDeprAccount;
    private Account $capitalAccount;
    private Account $retainedEarningsAccount;
    private Account $incomeAccount;
    private Account $otherIncomeAccount;
    private Account $expenseAccount;
    private Account $cogsAccount;
    private Treasury $treasury;
    private Bank $bank;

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

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
        Sanctum::actingAs($this->admin, ['*']);

        $this->treasuryAccount         = Account::where('code', Account::CODE_TREASURY)->firstOrFail();
        $this->bankAccount             = Account::where('code', Account::CODE_BANKS)->firstOrFail();
        $this->customerAccount         = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();
        $this->supplierAccount         = Account::where('code', Account::CODE_SUPPLIERS)->firstOrFail();
        $this->inventoryAccount        = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();
        $this->fixedAssetAccount       = Account::where('code', '1201')->firstOrFail();
        $this->accumDeprAccount        = Account::where('code', '1202')->firstOrFail();
        $this->capitalAccount          = Account::where('code', Account::CODE_PAID_CAPITAL)->firstOrFail();
        $this->retainedEarningsAccount = Account::where('code', Account::CODE_RETAINED_EARNINGS)->firstOrFail();
        $this->incomeAccount           = Account::where('code', Account::CODE_INCOME)->firstOrFail();
        $this->otherIncomeAccount      = Account::where('code', Account::CODE_SURPLUS_INCOME)->firstOrFail();
        $this->expenseAccount          = Account::where('code', Account::CODE_EXPENSES)->firstOrFail();
        $this->cogsAccount             = Account::where('code', Account::CODE_COGS)->firstOrFail();

        $this->treasury = Treasury::create([
            'name'            => 'الخزينة الرئيسية',
            'account_id'      => $this->treasuryAccount->id,
            'opening_balance' => 0.00,
            'current_balance' => 0.00,
            'is_active'       => true,
        ]);

        $this->bank = Bank::create([
            'name'            => 'بنك الخرطوم',
            'account_id'      => $this->bankAccount->id,
            'opening_balance' => 0.00,
            'current_balance' => 0.00,
            'is_active'       => true,
        ]);
    }

    public function test_general_journal_filters_adjustment_type_and_blocks_manual_closing(): void
    {
        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-01-10',
            'type'       => 'journal',
            'notes'      => 'إيداع رأس مال',
            'lines'      => [
                [
                    'account_id'      => $this->treasuryAccount->id,
                    'debit'           => 5000,
                    'credit'          => 0,
                    'sub_ledger_type' => 'treasury',
                    'sub_ledger_id'   => $this->treasury->id,
                ],
                [
                    'account_id' => $this->capitalAccount->id,
                    'debit'      => 0,
                    'credit'     => 5000,
                ],
            ],
        ])->assertCreated();

        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-12-30',
            'type'       => 'adjustment',
            'notes'      => 'تسوية إهلاك نهاية العام',
            'lines'      => [
                [
                    'account_id' => $this->expenseAccount->id,
                    'debit'      => 200,
                    'credit'     => 0,
                ],
                [
                    'account_id' => $this->accumDeprAccount->id,
                    'debit'      => 0,
                    'credit'     => 200,
                ],
            ],
        ])->assertCreated()->assertJsonPath('data.type', 'adjustment');

        // منع إنشاء قيد إقفال يدوياً عبر الواجهة
        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-12-31',
            'type'       => 'closing',
            'lines'      => [
                ['account_id' => $this->incomeAccount->id, 'debit' => 100, 'credit' => 0],
                ['account_id' => $this->retainedEarningsAccount->id, 'debit' => 0, 'credit' => 100],
            ],
        ])->assertStatus(422);

        // فلترة دفتر اليومية بالنوع والتاريخ وإجمالي الفترة
        $this->getJson('/api/journal-entries?from_date=2026-01-01&to_date=2026-12-31&sort=asc')
            ->assertOk()
            ->assertJsonPath('totals.entries_count', 2)
            ->assertJsonPath('totals.total_debit', 5200)
            ->assertJsonPath('totals.total_credit', 5200)
            ->assertJsonPath('totals.is_balanced', true);

        $this->getJson('/api/journal-entries?type=adjustment&search=إهلاك')
            ->assertOk()
            ->assertJsonPath('totals.entries_count', 1)
            ->assertJsonPath('totals.total_debit', 200);
    }

    public function test_full_accounting_cycle_statements_closing_and_carry_forward(): void
    {
        $customer = Customer::create([
            'name'            => 'عميل تجريبي',
            'account_id'      => $this->customerAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $supplier = Supplier::create([
            'name'            => 'مورد تجريبي',
            'account_id'      => $this->supplierAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        $employeeAccount = Account::create([
            'parent_id' => Account::where('code', Account::CODE_EMPLOYEE_PAYROLL)->firstOrFail()->id,
            'code'      => '21040001',
            'name'      => 'حساب الموظف: أحمد',
            'type'      => 'system',
            'nature'    => 'credit',
        ]);

        $employee = Employee::create([
            'name'            => 'أحمد',
            'account_id'      => $employeeAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active'       => true,
        ]);

        // 1. حركات 2026 قبل تفعيل السنوات المالية (محاكاة عميل قديم)
        // إيداع رأس مال نقدي 10000
        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-01-05',
            'type'       => 'journal',
            'lines'      => [
                ['account_id' => $this->treasuryAccount->id, 'debit' => 10000, 'credit' => 0, 'sub_ledger_type' => 'treasury', 'sub_ledger_id' => $this->treasury->id],
                ['account_id' => $this->capitalAccount->id, 'debit' => 0, 'credit' => 10000],
            ],
        ])->assertCreated();

        // شراء أصل ثابت 2000 نقداً
        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-02-01',
            'type'       => 'journal',
            'lines'      => [
                ['account_id' => $this->fixedAssetAccount->id, 'debit' => 2000, 'credit' => 0],
                ['account_id' => $this->treasuryAccount->id, 'debit' => 0, 'credit' => 2000, 'sub_ledger_type' => 'treasury', 'sub_ledger_id' => $this->treasury->id],
            ],
        ])->assertCreated();

        // تحويل داخلي من الخزينة للبنك 3000 (لا يجب أن يظهر كمقبوض أو مصروف في التدفق النقدي)
        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-03-01',
            'type'       => 'journal',
            'lines'      => [
                ['account_id' => $this->bankAccount->id, 'debit' => 3000, 'credit' => 0, 'sub_ledger_type' => 'bank', 'sub_ledger_id' => $this->bank->id],
                ['account_id' => $this->treasuryAccount->id, 'debit' => 0, 'credit' => 3000, 'sub_ledger_type' => 'treasury', 'sub_ledger_id' => $this->treasury->id],
            ],
        ])->assertCreated();

        // مبيعات آجلة 1500 للعميل + تكلفة بضاعة 900
        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-04-10',
            'type'       => 'journal',
            'lines'      => [
                ['account_id' => $this->customerAccount->id, 'debit' => 1500, 'credit' => 0, 'sub_ledger_type' => 'customer', 'sub_ledger_id' => $customer->id],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 1500],
                ['account_id' => $this->cogsAccount->id, 'debit' => 900, 'credit' => 0],
                ['account_id' => $this->inventoryAccount->id, 'debit' => 0, 'credit' => 900],
            ],
        ])->assertCreated();

        // تحصيل من العميل 1000 إلى البنك
        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-05-10',
            'type'       => 'receipt',
            'lines'      => [
                ['account_id' => $this->bankAccount->id, 'debit' => 1000, 'credit' => 0, 'sub_ledger_type' => 'bank', 'sub_ledger_id' => $this->bank->id],
                ['account_id' => $this->customerAccount->id, 'debit' => 0, 'credit' => 1000, 'sub_ledger_type' => 'customer', 'sub_ledger_id' => $customer->id],
            ],
        ])->assertCreated();

        // مصروف تشغيلي نقدي 250 + قيد إهلاك 100 + إيراد آخر 50 + استحقاق راتب موظف 300 على ذمته
        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-12-20',
            'type'       => 'adjustment',
            'lines'      => [
                ['account_id' => $this->expenseAccount->id, 'debit' => 250, 'credit' => 0],
                ['account_id' => $this->treasuryAccount->id, 'debit' => 0, 'credit' => 250, 'sub_ledger_type' => 'treasury', 'sub_ledger_id' => $this->treasury->id],
            ],
        ])->assertCreated();

        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-12-25',
            'type'       => 'adjustment',
            'lines'      => [
                ['account_id' => $this->expenseAccount->id, 'debit' => 100, 'credit' => 0],
                ['account_id' => $this->accumDeprAccount->id, 'debit' => 0, 'credit' => 100],
            ],
        ])->assertCreated();

        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-12-28',
            'type'       => 'journal',
            'lines'      => [
                ['account_id' => $this->treasuryAccount->id, 'debit' => 50, 'credit' => 0, 'sub_ledger_type' => 'treasury', 'sub_ledger_id' => $this->treasury->id],
                ['account_id' => $this->otherIncomeAccount->id, 'debit' => 0, 'credit' => 50],
            ],
        ])->assertCreated();

        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-12-29',
            'type'       => 'journal',
            'lines'      => [
                ['account_id' => $this->supplierAccount->id, 'debit' => 0, 'credit' => 400, 'sub_ledger_type' => 'supplier', 'sub_ledger_id' => $supplier->id],
                ['account_id' => $this->inventoryAccount->id, 'debit' => 400, 'credit' => 0],
            ],
        ])->assertCreated();

        // حركة موظف كدفتر مساعد
        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-12-29',
            'type'       => 'journal',
            'lines'      => [
                ['account_id' => $this->expenseAccount->id, 'debit' => 300, 'credit' => 0],
                ['account_id' => $employeeAccount->id, 'debit' => 0, 'credit' => 300, 'sub_ledger_type' => 'employee', 'sub_ledger_id' => $employee->id],
            ],
        ])->assertCreated();

        // إجمالي الإيرادات = 1500 (تشغيلي) + 50 (أخرى) = 1550
        // إجمالي التكاليف والمصروفات = 900 (COGS) + (250 + 100 + 300 = 650 مصروفات تشغيلية) = 1550
        // لنجعل هناك ربحاً صافياً بإضافة إيراد نقدي 500
        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-12-30',
            'type'       => 'journal',
            'lines'      => [
                ['account_id' => $this->treasuryAccount->id, 'debit' => 500, 'credit' => 0, 'sub_ledger_type' => 'treasury', 'sub_ledger_id' => $this->treasury->id],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 500],
            ],
        ])->assertCreated();
        // الآن: إيراد تشغيلي = 2000، تكلفة مبيعات = 900 => مجمل الربح = 1100
        // مصروفات تشغيلية = 650 => الربح التشغيلي = 450
        // إيرادات أخرى = 50 => صافي الربح = 500

        // تفعيل مركز تكلفة بعد القيود التاريخية للتأكد من أن الإقفال يتجاوز إلزامية المركز على القيود القديمة
        CostCenter::create([
            'code'      => 'BR-01',
            'name'      => 'الفرع الرئيسي',
            'is_active' => true,
        ]);

        // 2. إنشاء السنتين الماليتين 2026 و 2027 (الربط التلقائي للقيود التاريخية)
        $fy2026Id = $this->postJson('/api/fiscal-years', [
            'name'       => '2026',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
        ])->assertCreated()->json('data.id');

        $fy2027Id = $this->postJson('/api/fiscal-years', [
            'name'       => '2027',
            'start_date' => '2027-01-01',
            'end_date'   => '2027-12-31',
        ])->assertCreated()->json('data.id');

        // 3. فحص قائمة الدخل متعددة المراحل
        $this->getJson("/api/reports/financial/income-statement?fiscal_year_id={$fy2026Id}")
            ->assertOk()
            ->assertJsonPath('grandSummary.operating_revenues', 2000)
            ->assertJsonPath('grandSummary.cost_of_goods_sold', 900)
            ->assertJsonPath('grandSummary.gross_profit', 1100)
            ->assertJsonPath('grandSummary.operating_expenses', 650)
            ->assertJsonPath('grandSummary.operating_profit', 450)
            ->assertJsonPath('grandSummary.other_revenues', 50)
            ->assertJsonPath('grandSummary.net_profit', 500)
            ->assertJsonPath('net_profit', 500);

        // 4. فحص حساب الأرباح والخسائر
        $this->getJson("/api/reports/financial/profit-and-loss?fiscal_year_id={$fy2026Id}")
            ->assertOk()
            ->assertJsonPath('grandSummary.total_credit', 2050)
            ->assertJsonPath('grandSummary.total_debit', 1550)
            ->assertJsonPath('grandSummary.net_profit', 500)
            ->assertJsonPath('grandSummary.retained_earnings_account_code', '2203')
            ->assertJsonPath('grandSummary.is_closed_in_fiscal_year', false);

        // 5. فحص الأستاذ العام على الحساب الأب (11 الأصول المتداولة) والأستاذ المساعد والمطابقة
        $currentAssetsParent = Account::where('code', '11')->firstOrFail();
        $this->getJson("/api/reports/financial/account-ledger?account_id={$currentAssetsParent->id}&fiscal_year_id={$fy2026Id}")
            ->assertOk()
            ->assertJsonPath('grandSummary.is_parent', true);

        $this->getJson("/api/reports/financial/sub-ledger-summary?sub_ledger_type=customer&fiscal_year_id={$fy2026Id}")
            ->assertOk()
            ->assertJsonPath('grandSummary.total_closing_balance', 500)
            ->assertJsonPath('grandSummary.control_account_balance', 500)
            ->assertJsonPath('grandSummary.is_reconciled', true);

        $this->getJson("/api/reports/financial/sub-ledger?sub_ledger_type=employee&sub_ledger_id={$employee->id}&fiscal_year_id={$fy2026Id}")
            ->assertOk()
            ->assertJsonPath('grandSummary.closing_balance', 300);

        // 6. فحص ميزان المراجعة بالأرصدة والحساب العكسي 1202 وتصعيد الآباء
        $tbResponse = $this->getJson("/api/reports/financial/trial-balance?fiscal_year_id={$fy2026Id}")
            ->assertOk()
            ->assertJsonPath('totals.is_balanced', true)
            ->assertJsonPath('totals.is_balances_balanced', true);

        $tbRows = collect($tbResponse->json('data'));
        $accumDeprRow = $tbRows->firstWhere('code', '1202');
        $fixedParentRow = $tbRows->firstWhere('code', '12');
        $this->assertEquals('دائن', $accumDeprRow['nature']);
        $this->assertEquals(100, $accumDeprRow['closing_credit']);
        $this->assertEquals(1900, $fixedParentRow['closing_debit']);

        // 7. فحص قائمة التدفقات النقدية (خزينة = 10000 - 2000 - 3000 - 250 + 50 + 500 = 5300، بنك = 3000 + 1000 = 4000 => الإجمالي 9300)
        $this->getJson("/api/reports/financial/cash-flow?fiscal_year_id={$fy2026Id}")
            ->assertOk()
            ->assertJsonPath('grandSummary.opening_cash_balance', 0)
            ->assertJsonPath('grandSummary.closing_cash_balance', 9300)
            ->assertJsonPath('grandSummary.investing_cash_flow', -2000)
            ->assertJsonPath('grandSummary.financing_cash_flow', 10000)
            ->assertJsonPath('grandSummary.operating_cash_flow', 1300);

        // 8. منع إغلاق 2027 قبل إغلاق 2026
        $this->postJson("/api/fiscal-years/{$fy2027Id}/close")
            ->assertStatus(422);

        // 9. إغلاق 2026 آلياً
        $closeResponse = $this->postJson("/api/fiscal-years/{$fy2026Id}/close")
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');

        $closingEntryId = $closeResponse->json('data.closing_journal_entry_id');
        $this->assertNotNull($closingEntryId);

        // التحقق من ترحيل صافي الربح (500) إلى حساب 2203 وتصفير الإيرادات والمصروفات
        $this->assertEquals(500.00, (float) $this->retainedEarningsAccount->fresh()->current_balance);
        $this->assertEquals(0.00, (float) $this->incomeAccount->fresh()->current_balance);
        $this->assertEquals(0.00, (float) $this->expenseAccount->fresh()->current_balance);

        // قائمة الدخل لسنة 2026 المغلقة تظل تعرض الأرباح الحقيقية (تستثني قيد الإقفال)
        $this->getJson("/api/reports/financial/income-statement?fiscal_year_id={$fy2026Id}")
            ->assertOk()
            ->assertJsonPath('net_profit', 500);

        // الميزانية العمومية لسنة 2026 بعد الإقفال: الأرباح غير المقفلة = 0، و 2203 = 500، ومتوازنة تماماً
        $bsResponse = $this->getJson("/api/reports/financial/balance-sheet?fiscal_year_id={$fy2026Id}")
            ->assertOk()
            ->assertJsonPath('grandSummary.current_period_net_profit', 0)
            ->assertJsonPath('is_perfectly_balanced', true);

        $bsEquityItems = collect($bsResponse->json('sections.equity.items'));
        $this->assertEquals(500, $bsEquityItems->firstWhere('code', '2203')['balance']);

        // 10. ترحيل الأرصدة تلقائياً إلى السنة الجديدة 2027
        $tb2027 = $this->getJson("/api/reports/financial/trial-balance?fiscal_year_id={$fy2027Id}")
            ->assertOk()
            ->assertJsonPath('totals.is_balances_balanced', true);

        $tb2027Rows = collect($tb2027->json('data'));
        $this->assertEquals(5300, $tb2027Rows->firstWhere('code', Account::CODE_TREASURY)['opening_debit']);
        $this->assertEquals(4000, $tb2027Rows->firstWhere('code', Account::CODE_BANKS)['opening_debit']);
        $this->assertEquals(500, $tb2027Rows->firstWhere('code', Account::CODE_RETAINED_EARNINGS)['opening_credit']);
        $this->assertEquals(0, $tb2027Rows->firstWhere('code', Account::CODE_INCOME)['opening_balance']);
        $this->assertEquals(0, $tb2027Rows->firstWhere('code', Account::CODE_EXPENSES)['opening_balance']);

        $this->getJson("/api/reports/financial/cash-flow?fiscal_year_id={$fy2027Id}")
            ->assertOk()
            ->assertJsonPath('grandSummary.opening_cash_balance', 9300)
            ->assertJsonPath('grandSummary.closing_cash_balance', 9300);

        // 11. منع حذف أو تعديل قيد الإقفال مباشرة عبر شاشة القيود
        $this->deleteJson("/api/journal-entries/{$closingEntryId}")
            ->assertStatus(422);

        // 12. إعادة فتح 2026 يعكس قيد الإقفال ويعيد 2203 لصفر
        $this->postJson("/api/fiscal-years/{$fy2026Id}/reopen")
            ->assertOk()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.closing_journal_entry_id', null);

        $this->assertEquals(0.00, (float) $this->retainedEarningsAccount->fresh()->current_balance);
        $this->assertNull(JournalEntry::find($closingEntryId));

        // إعادة الإغلاق تعمل بنجاح مرة أخرى
        $this->postJson("/api/fiscal-years/{$fy2026Id}/close")
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');
    }

    public function test_legacy_unassigned_prior_pnl_blocks_closing_until_covered(): void
    {
        // قيد إيراد قديم في 2025 قبل أول سنة مالية 2026
        $this->postJson('/api/journal-entries', [
            'entry_date' => '2025-12-20',
            'type'       => 'journal',
            'lines'      => [
                ['account_id' => $this->treasuryAccount->id, 'debit' => 500, 'credit' => 0],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 500],
            ],
        ])->assertCreated();

        $fy2026Id = $this->postJson('/api/fiscal-years', [
            'name'       => '2026',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/fiscal-years/{$fy2026Id}/close")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fiscal_year']);
    }
}
