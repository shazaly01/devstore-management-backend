<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\OpeningStock;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Treasury;
use App\Models\User;
use App\Models\Voucher;
use App\Services\LicenseService;
use App\Services\OnlineBackupService;
use App\Services\SubLedgerOpeningBalanceService;
use Carbon\Carbon;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class FiscalYearTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Account $treasuryAccount;
    private Account $incomeAccount;
    private Account $expenseAccount;
    private Account $customerAccount;
    private Treasury $treasury;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            PermissionSeeder::class,
            FinancialStructureSeeder::class,
        ]);

        // تجاوز فحص الترخيص في بيئة الاختبار لمنع وضع القراءة فقط
        $this->mock(LicenseService::class, function ($mock) {
            $mock->shouldReceive('getStatus')->andReturn([
                'is_read_only' => false,
                'status'       => 'active',
                'message'      => 'active',
            ]);
            $mock->shouldReceive('ensureActiveLicense')->andReturnNull();
        });

        // محاكاة توليد نسخة ما قبل الإقفال لتفادي تشغيل mysqldump في اختبارات السنوات المالية العادية
        $backupMock = Mockery::mock(OnlineBackupService::class)->makePartial();
        $backupMock->shouldReceive('generateFiscalYearBackup')
            ->andReturnUsing(function (FiscalYear $fy) {
                return [
                    'success'      => true,
                    'filename'     => "panda_pharma_test_FYCLOSE_FY{$fy->id}_2026-12-31_23h59m59s.sql.gz",
                    'is_protected' => true,
                    'backup_type'  => 'fiscal_year_close',
                ];
            });
        $this->app->instance(OnlineBackupService::class, $backupMock);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');

        $this->treasuryAccount = Account::where('code', Account::CODE_TREASURY)->firstOrFail();
        $this->incomeAccount   = Account::where('code', Account::CODE_INCOME)->firstOrFail();
        $this->expenseAccount  = Account::where('code', Account::CODE_EXPENSES)->firstOrFail();
        $this->customerAccount = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();

        $this->treasury = Treasury::create([
            'name'            => 'الخزينة الرئيسية',
            'account_id'      => $this->treasuryAccount->id,
            'opening_balance' => 0.00,
            'current_balance' => 0.00,
            'is_active'       => true,
        ]);

        Sanctum::actingAs($this->admin, ['*']);
    }

    public function test_graceful_fallback_when_no_fiscal_years_exist(): void
    {
        $today = Carbon::today()->toDateString();

        $createResponse = $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-FALLBACK-01',
            'entry_date'   => $today,
            'type'         => 'journal',
            'notes'        => 'قيد قبل تفعيل السنوات المالية',
            'lines'        => [
                [
                    'account_id'      => $this->treasuryAccount->id,
                    'debit'           => 500,
                    'credit'          => 0,
                    'sub_ledger_type' => Treasury::class,
                    'sub_ledger_id'   => $this->treasury->id,
                ],
                [
                    'account_id' => $this->incomeAccount->id,
                    'debit'      => 0,
                    'credit'     => 500,
                ],
            ],
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.fiscal_year_id', null);

        $entryId = $createResponse->json('data.id');

        // التقارير تعمل بشكل طبيعي بدون تمرير fiscal_year_id
        $this->getJson('/api/reports/financial/income-statement')
            ->assertOk()
            ->assertJsonPath('total_revenues', 500);

        $this->deleteJson("/api/journal-entries/{$entryId}")
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_fiscal_year_crud_overlap_protection_and_auto_attachment(): void
    {
        // إنشاء قيود تاريخية قبل وجود أي سنة مالية
        $entry2025Id = $this->postJson('/api/journal-entries', [
            'entry_date'   => '2025-12-15',
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->treasuryAccount->id, 'debit' => 300, 'credit' => 0],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 300],
            ],
        ])->assertCreated()->json('data.id');

        $entry2026Id = $this->postJson('/api/journal-entries', [
            'entry_date'   => '2026-03-10',
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->treasuryAccount->id, 'debit' => 700, 'credit' => 0],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 700],
            ],
        ])->assertCreated()->json('data.id');

        // إنشاء السنة المالية 2026 يجب أن يربط قيد 2026 تلقائياً ويترك قيد 2025 فارغاً
        $fy2026Response = $this->postJson('/api/fiscal-years', [
            'name'       => 'السنة المالية 2026',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
        ]);

        $fy2026Response->assertCreated()
            ->assertJsonPath('data.entries_count', 1)
            ->assertJsonPath('data.status', 'open');

        $fy2026Id = $fy2026Response->json('data.id');

        $this->assertEquals($fy2026Id, JournalEntry::whereKey($entry2026Id)->value('fiscal_year_id'));
        $this->assertNull(JournalEntry::whereKey($entry2025Id)->value('fiscal_year_id'));

        // منع تداخل التواريخ
        $this->postJson('/api/fiscal-years', [
            'name'       => 'سنة متداخلة',
            'start_date' => '2026-06-01',
            'end_date'   => '2027-05-31',
        ])->assertStatus(422)->assertJsonValidationErrors(['start_date']);

        // منع تقليص التواريخ إذا أخرجت قيوداً مرتبطة عن النطاق
        $this->putJson("/api/fiscal-years/{$fy2026Id}", [
            'name'       => 'السنة المالية 2026',
            'start_date' => '2026-04-01',
            'end_date'   => '2026-12-31',
        ])->assertStatus(422)->assertJsonValidationErrors(['start_date']);

        // منع حذف سنة مرتبطة بقيود
        $this->deleteJson("/api/fiscal-years/{$fy2026Id}")
            ->assertStatus(422);

        // إنشاء سنة فارغة ثم حذفها ثم إعادة إنشائها بنفس الاسم
        $fy2027Id = $this->postJson('/api/fiscal-years', [
            'name'       => 'السنة المالية 2027',
            'start_date' => '2027-01-01',
            'end_date'   => '2027-12-31',
        ])->assertCreated()->json('data.id');

        $this->deleteJson("/api/fiscal-years/{$fy2027Id}")->assertOk();

        $this->postJson('/api/fiscal-years', [
            'name'       => 'السنة المالية 2027',
            'start_date' => '2027-01-01',
            'end_date'   => '2027-12-31',
        ])->assertCreated();
    }

    public function test_closed_and_out_of_range_periods_block_journal_entries_and_vouchers(): void
    {
        $today = Carbon::today()->toDateString();
        $yearStart = Carbon::today()->startOfYear()->toDateString();
        $yearEnd = Carbon::today()->endOfYear()->toDateString();

        $fyId = $this->postJson('/api/fiscal-years', [
            'name'       => 'السنة الحالية',
            'start_date' => $yearStart,
            'end_date'   => $yearEnd,
        ])->assertCreated()->json('data.id');

        // قيد خارج نطاق السنة المالية مرفوض بـ 422
        $outsideDate = Carbon::today()->subYears(2)->toDateString();
        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-OUTSIDE',
            'entry_date'   => $outsideDate,
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->treasuryAccount->id, 'debit' => 100, 'credit' => 0],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 100],
            ],
        ])->assertStatus(422)->assertJsonPath('success', false);

        $customer = Customer::create([
            'name'            => 'عميل اختبار السندات',
            'account_id'      => $this->customerAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        // سند قبض داخل السنة المفتوحة يُربط تلقائياً
        $voucherResponse = $this->postJson('/api/vouchers', [
            'voucher_type'    => 'receipt',
            'account_id'      => $this->customerAccount->id,
            'sub_ledger_type' => 'customer',
            'sub_ledger_id'   => $customer->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 250,
            'voucher_date'    => $today,
            'notes'           => 'تحصيل داخل السنة المفتوحة',
        ]);

        $voucherResponse->assertCreated();
        $voucherId = $voucherResponse->json('data.id');
        $journalEntryId = $voucherResponse->json('data.journal_entry_id');
        $this->assertEquals($fyId, JournalEntry::findOrFail($journalEntryId)->fiscal_year_id);

        // إغلاق السنة المالية
        $this->postJson("/api/fiscal-years/{$fyId}/close")
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');

        // منع الحذف داخل السنة المغلقة (يجب عدم حذف السنة المغلقة أيضاً)
        $this->deleteJson("/api/fiscal-years/{$fyId}")->assertStatus(422);

        // منع تعديل أو حذف السند أو إنشاء قيد جديد في السنة المغلقة بـ 422
        $this->putJson("/api/journal-entries/{$journalEntryId}", [
            'entry_number' => 'JV-CLOSED-UPDATE',
            'entry_date'   => $today,
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->treasuryAccount->id, 'debit' => 250, 'credit' => 0],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 250],
            ],
        ])->assertStatus(422)->assertJsonPath('success', false);

        $this->deleteJson("/api/vouchers/{$voucherId}")
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-CLOSED-FAIL',
            'entry_date'   => $today,
            'type'         => 'journal',
            'lines'        => [
                ['account_id' => $this->treasuryAccount->id, 'debit' => 100, 'credit' => 0],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 100],
            ],
        ])->assertStatus(422)->assertJsonPath('success', false);

        // إعادة فتح السنة ثم السماح بالحذف
        $this->postJson("/api/fiscal-years/{$fyId}/reopen")
            ->assertOk()
            ->assertJsonPath('data.status', 'open');

        $this->deleteJson("/api/vouchers/{$voucherId}")->assertOk();
    }

    public function test_sub_ledger_opening_balance_uses_open_fiscal_year_start_date(): void
    {
        // سنة مالية لا تبدأ في 1 يناير (مثلاً تبدأ قبل شهر وتنتهي بعد 11 شهراً)
        $customStart = Carbon::today()->subMonth()->toDateString();
        $customEnd = Carbon::today()->addMonths(11)->toDateString();

        $fy = FiscalYear::create([
            'name'       => 'سنة مخصصة',
            'start_date' => $customStart,
            'end_date'   => $customEnd,
            'status'     => FiscalYear::STATUS_OPEN,
        ]);

        $customer = Customer::create([
            'name'            => 'عميل رصيد افتتاحي',
            'account_id'      => $this->customerAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        app(SubLedgerOpeningBalanceService::class)->syncOpeningBalance($customer, 1200.00);

        $openingEntry = JournalEntry::where('entry_number', "OP-CUSTOMER-{$customer->id}")->firstOrFail();
        $this->assertEquals($fy->id, $openingEntry->fiscal_year_id);
        $this->assertEquals($customStart, $openingEntry->entry_date->toDateString());
    }

    public function test_optional_fiscal_year_filter_in_financial_reports(): void
    {
        $fy2025 = FiscalYear::create([
            'name'       => '2025',
            'start_date' => '2025-01-01',
            'end_date'   => '2025-12-31',
            'status'     => FiscalYear::STATUS_OPEN,
        ]);

        $fy2026 = FiscalYear::create([
            'name'       => '2026',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
            'status'     => FiscalYear::STATUS_OPEN,
        ]);

        // قيد 2025: إيراد 1000 ومصروف 200
        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-RPT-2025',
            'entry_date'   => '2025-05-10',
            'type'         => 'journal',
            'lines'        => [
                [
                    'account_id'      => $this->treasuryAccount->id,
                    'debit'           => 1000,
                    'credit'          => 0,
                    'sub_ledger_type' => Treasury::class,
                    'sub_ledger_id'   => $this->treasury->id,
                ],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 1000],
            ],
        ])->assertCreated();

        // قيد 2026: إيراد 400
        $this->postJson('/api/journal-entries', [
            'entry_number' => 'JV-RPT-2026',
            'entry_date'   => '2026-02-15',
            'type'         => 'journal',
            'lines'        => [
                [
                    'account_id'      => $this->treasuryAccount->id,
                    'debit'           => 400,
                    'credit'          => 0,
                    'sub_ledger_type' => Treasury::class,
                    'sub_ledger_id'   => $this->treasury->id,
                ],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 400],
            ],
        ])->assertCreated();

        // بدون فلتر: الإيراد التراكمي 1400
        $this->getJson('/api/reports/financial/income-statement')
            ->assertOk()
            ->assertJsonPath('total_revenues', 1400);

        // بفلتر 2026: الإيراد 400 فقط
        $this->getJson("/api/reports/financial/income-statement?fiscal_year_id={$fy2026->id}")
            ->assertOk()
            ->assertJsonPath('total_revenues', 400);

        // كشف الحساب العام بفلتر 2025: إجمالي المدين 1000
        $this->getJson("/api/reports/financial/account-ledger?account_id={$this->treasuryAccount->id}&fiscal_year_id={$fy2025->id}")
            ->assertOk()
            ->assertJsonPath('grandSummary.total_period_debit', 1000);

        // كشف الحساب المساعد بفلتر 2026: إجمالي المدين 400
        $this->getJson("/api/reports/financial/sub-ledger?sub_ledger_type=treasury&sub_ledger_id={$this->treasury->id}&fiscal_year_id={$fy2026->id}")
            ->assertOk()
            ->assertJsonPath('grandSummary.total_period_debit', 400);

        // ميزان المراجعة بفلتر 2026: إجمالي الفترة 400
        $this->getJson("/api/reports/financial/trial-balance?fiscal_year_id={$fy2026->id}")
            ->assertOk()
            ->assertJsonPath('totals.total_period_debit', 400)
            ->assertJsonPath('totals.is_balanced', true);

        // الميزانية العمومية بفلتر 2025: التراكمي حتى نهاية 2025 = 1000 ومتوازنة
        $this->getJson("/api/reports/financial/balance-sheet?fiscal_year_id={$fy2025->id}")
            ->assertOk()
            ->assertJsonPath('grandSummary.total_assets', 1000)
            ->assertJsonPath('is_perfectly_balanced', true);

        // كشف حساب الشجرة بفلتر 2026: سطر واحد فقط
        $this->getJson("/api/accounts/{$this->treasuryAccount->id}/statement?fiscal_year_id={$fy2026->id}")
            ->assertOk()
            ->assertJsonCount(1, 'statement');
    }

    public function test_unauthorized_user_cannot_manage_fiscal_years(): void
    {
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('fiscal_year.view');

        Sanctum::actingAs($viewer, ['*']);

        $this->getJson('/api/fiscal-years')->assertOk();

        $this->postJson('/api/fiscal-years', [
            'name'       => '2026',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
        ])->assertForbidden();

        $fy = FiscalYear::create([
            'name'       => '2026',
            'start_date' => '2026-01-01',
            'end_date'   => '2026-12-31',
            'status'     => FiscalYear::STATUS_OPEN,
        ]);

        $this->getJson("/api/fiscal-years/{$fy->id}/closing-preview")->assertForbidden();
    }

    public function test_closing_short_2026_after_2027_transactions_preserves_2027_balances_and_allows_reopen_reclose(): void
    {
        $fy2026Id = $this->postJson('/api/fiscal-years', [
            'name'       => '2026 (فترة انتقالية)',
            'start_date' => '2026-12-21',
            'end_date'   => '2026-12-31',
        ])->assertCreated()->json('data.id');

        $fy2027Id = $this->postJson('/api/fiscal-years', [
            'name'       => '2027',
            'start_date' => '2027-01-01',
            'end_date'   => '2027-12-31',
        ])->assertCreated()->json('data.id');

        $rentExpense = Expense::create([
            'name'       => 'إيجار',
            'account_id' => $this->expenseAccount->id,
            'is_active'  => true,
        ]);

        // رصيد افتتاحي في 2026-12-21 بقيمة 10000 للخزينة
        app(SubLedgerOpeningBalanceService::class)->syncOpeningBalance($this->treasury, 10000.00);

        // حركات 2026: إيراد 3000 ومصروف إيجار 200 -> صافي ربح 2800
        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-12-25',
            'type'       => 'journal',
            'lines'      => [
                [
                    'account_id'      => $this->treasuryAccount->id,
                    'debit'           => 3000,
                    'credit'          => 0,
                    'sub_ledger_type' => Treasury::class,
                    'sub_ledger_id'   => $this->treasury->id,
                ],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 3000],
            ],
        ])->assertCreated();

        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-12-26',
            'type'       => 'journal',
            'lines'      => [
                [
                    'account_id'      => $this->expenseAccount->id,
                    'debit'           => 200,
                    'credit'          => 0,
                    'sub_ledger_type' => Expense::class,
                    'sub_ledger_id'   => $rentExpense->id,
                ],
                [
                    'account_id'      => $this->treasuryAccount->id,
                    'debit'           => 0,
                    'credit'          => 200,
                    'sub_ledger_type' => Treasury::class,
                    'sub_ledger_id'   => $this->treasury->id,
                ],
            ],
        ])->assertCreated();

        // حركات 2027 قبل إغلاق 2026: إيراد 1500 ومصروف إيجار 300
        $this->postJson('/api/journal-entries', [
            'entry_date' => '2027-01-02',
            'type'       => 'journal',
            'lines'      => [
                [
                    'account_id'      => $this->treasuryAccount->id,
                    'debit'           => 1500,
                    'credit'          => 0,
                    'sub_ledger_type' => Treasury::class,
                    'sub_ledger_id'   => $this->treasury->id,
                ],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 1500],
            ],
        ])->assertCreated();

        $this->postJson('/api/journal-entries', [
            'entry_date' => '2027-01-03',
            'type'       => 'journal',
            'lines'      => [
                [
                    'account_id'      => $this->expenseAccount->id,
                    'debit'           => 300,
                    'credit'          => 0,
                    'sub_ledger_type' => Expense::class,
                    'sub_ledger_id'   => $rentExpense->id,
                ],
                [
                    'account_id'      => $this->treasuryAccount->id,
                    'debit'           => 0,
                    'credit'          => 300,
                    'sub_ledger_type' => Treasury::class,
                    'sub_ledger_id'   => $this->treasury->id,
                ],
            ],
        ])->assertCreated();

        // معاينة جاهزية إغلاق 2026
        $this->getJson("/api/fiscal-years/{$fy2026Id}/closing-preview")
            ->assertOk()
            ->assertJsonPath('data.can_close', true)
            ->assertJsonPath('data.has_next_year', true)
            ->assertJsonPath('data.pending_drafts.total', 0)
            ->assertJsonPath('data.closing_summary.total_revenues', 3000)
            ->assertJsonPath('data.closing_summary.total_expenses', 200)
            ->assertJsonPath('data.closing_summary.net_result', 2800)
            ->assertJsonPath('data.closing_summary.outcome_type', 'profit')
            ->assertJsonCount(0, 'data.blockers')
            ->assertJsonCount(0, 'data.warnings');

        // إغلاق 2026 بعد وجود حركات في 2027 مع التأكد من إرجاع اسم نسخة الإقفال المميزة
        $this->postJson("/api/fiscal-years/{$fy2026Id}/close")
            ->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('backup_file', "panda_pharma_test_FYCLOSE_FY{$fy2026Id}_2026-12-31_23h59m59s.sql.gz");

        $retainedAccount = Account::where('code', Account::CODE_RETAINED_EARNINGS)->firstOrFail();

        $this->assertEquals(1500.0, (float) $this->incomeAccount->fresh()->current_balance);
        $this->assertEquals(300.0, (float) $this->expenseAccount->fresh()->current_balance);
        $this->assertEquals(300.0, (float) $rentExpense->fresh()->current_balance);
        $this->assertEquals(2800.0, (float) $retainedAccount->fresh()->current_balance);
        $this->assertEquals(14000.0, (float) $this->treasuryAccount->fresh()->current_balance);

        // ميزان المراجعة لسنة 2027 متوازن وحسابات الإيرادات/المصروفات تبدأ بصفر
        $tb2027 = $this->getJson("/api/reports/financial/trial-balance?fiscal_year_id={$fy2027Id}")
            ->assertOk()
            ->assertJsonPath('totals.is_balanced', true)
            ->assertJsonPath('totals.is_balances_balanced', true)
            ->json('data');

        $tbByCode = collect($tb2027)->keyBy('code');
        $this->assertEquals(0.0, (float) $tbByCode[Account::CODE_INCOME]['opening_balance']);
        $this->assertEquals(0.0, (float) $tbByCode[Account::CODE_EXPENSES]['opening_balance']);
        $this->assertEquals(2800.0, (float) $tbByCode[Account::CODE_RETAINED_EARNINGS]['opening_balance']);

        // منع تعديل نطاق تواريخ سنة مغلقة دون إعادة فتحها
        $this->putJson("/api/fiscal-years/{$fy2026Id}", [
            'name'       => '2026 (فترة انتقالية)',
            'start_date' => '2026-12-01',
            'end_date'   => '2026-12-31',
            'status'     => 'closed',
        ])->assertStatus(422)->assertJsonValidationErrors(['start_date']);

        // إعادة فتح 2026 مسموحة رغم وجود حركات في 2027 المفتوحة، وإضافة مصروف منسي 50 ثم إعادة الإغلاق
        $this->postJson("/api/fiscal-years/{$fy2026Id}/reopen")
            ->assertOk()
            ->assertJsonPath('data.status', 'open');

        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-12-30',
            'type'       => 'adjustment',
            'lines'      => [
                [
                    'account_id'      => $this->expenseAccount->id,
                    'debit'           => 50,
                    'credit'          => 0,
                    'sub_ledger_type' => Expense::class,
                    'sub_ledger_id'   => $rentExpense->id,
                ],
                [
                    'account_id'      => $this->treasuryAccount->id,
                    'debit'           => 0,
                    'credit'          => 50,
                    'sub_ledger_type' => Treasury::class,
                    'sub_ledger_id'   => $this->treasury->id,
                ],
            ],
        ])->assertCreated();

        $this->postJson("/api/fiscal-years/{$fy2026Id}/close")
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');

        $this->assertEquals(2750.0, (float) $retainedAccount->fresh()->current_balance);
        $this->assertEquals(300.0, (float) $this->expenseAccount->fresh()->current_balance);
        $this->assertEquals(300.0, (float) $rentExpense->fresh()->current_balance);
        $this->assertEquals(13950.0, (float) $this->treasuryAccount->fresh()->current_balance);
    }

    public function test_closing_preview_and_close_block_all_pending_draft_types(): void
    {
        $fyId = $this->postJson('/api/fiscal-years', [
            'name'       => '2026 (فترة انتقالية)',
            'start_date' => '2026-12-21',
            'end_date'   => '2026-12-31',
        ])->assertCreated()->json('data.id');

        $inventoryAccount = Account::where('code', Account::CODE_INVENTORY)->firstOrFail();
        $supplierAccount = Account::where('code', Account::CODE_SUPPLIERS)->firstOrFail();

        $storeA = Store::create([
            'name'       => 'المخزن الرئيسي',
            'account_id' => $inventoryAccount->id,
            'is_active'  => true,
        ]);
        $storeB = Store::create([
            'name'       => 'المخزن الفرعي',
            'account_id' => $inventoryAccount->id,
            'is_active'  => true,
        ]);
        $customer = Customer::create([
            'name'            => 'عميل مسودة',
            'account_id'      => $this->customerAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);
        $supplier = Supplier::create([
            'name'            => 'مورد مسودة',
            'account_id'      => $supplierAccount->id,
            'opening_balance' => 0,
            'current_balance' => 0,
        ]);

        Purchase::create([
            'invoice_type' => 'purchase',
            'status'       => Purchase::STATUS_DRAFT,
            'store_id'     => $storeA->id,
            'supplier_id'  => $supplier->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2026-12-22',
            'payment_type' => 'credit',
            'subtotal'     => 100,
            'grand_total'  => 100,
        ]);

        Sale::create([
            'invoice_type' => 'sale',
            'status'       => Sale::STATUS_DRAFT,
            'store_id'     => $storeA->id,
            'customer_id'  => $customer->id,
            'user_id'      => $this->admin->id,
            'invoice_date' => '2026-12-23',
            'payment_type' => 'credit',
            'subtotal'     => 100,
            'grand_total'  => 100,
        ]);

        Voucher::create([
            'voucher_type'    => 'receipt',
            'status'          => Voucher::STATUS_DRAFT,
            'account_id'      => $this->customerAccount->id,
            'sub_ledger_type' => Customer::class,
            'sub_ledger_id'   => $customer->id,
            'payment_method'  => 'cash',
            'fund_account_id' => $this->treasuryAccount->id,
            'treasury_id'     => $this->treasury->id,
            'amount'          => 50,
            'voucher_date'    => '2026-12-24',
            'user_id'         => $this->admin->id,
        ]);

        OpeningStock::create([
            'store_id'     => $storeA->id,
            'opening_date' => '2026-12-25',
            'status'       => OpeningStock::STATUS_DRAFT,
            'user_id'      => $this->admin->id,
        ]);

        StockAdjustment::create([
            'store_id'        => $storeA->id,
            'adjustment_date' => '2026-12-26',
            'status'          => StockAdjustment::STATUS_DRAFT,
            'user_id'         => $this->admin->id,
        ]);

        StockTransfer::create([
            'transfer_number' => 'TRF-DRAFT-2026-001',
            'transfer_date'   => '2026-12-27',
            'from_store_id'   => $storeA->id,
            'to_store_id'     => $storeB->id,
            'status'          => StockTransfer::STATUS_DRAFT,
            'user_id'         => $this->admin->id,
        ]);

        $this->getJson("/api/fiscal-years/{$fyId}/closing-preview")
            ->assertOk()
            ->assertJsonPath('data.can_close', false)
            ->assertJsonPath('data.has_next_year', false)
            ->assertJsonPath('data.pending_drafts.purchases', 1)
            ->assertJsonPath('data.pending_drafts.sales', 1)
            ->assertJsonPath('data.pending_drafts.vouchers', 1)
            ->assertJsonPath('data.pending_drafts.opening_stocks', 1)
            ->assertJsonPath('data.pending_drafts.stock_adjustments', 1)
            ->assertJsonPath('data.pending_drafts.stock_transfers', 1)
            ->assertJsonPath('data.pending_drafts.total', 6)
            ->assertJsonCount(1, 'data.blockers')
            ->assertJsonCount(2, 'data.warnings');

        $closeResponse = $this->postJson("/api/fiscal-years/{$fyId}/close")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fiscal_year']);

        $message = implode(' ', $closeResponse->json('errors.fiscal_year'));
        $this->assertStringContainsString('فواتير مشتريات', $message);
        $this->assertStringContainsString('فواتير مبيعات', $message);
        $this->assertStringContainsString('سندات مالية', $message);
        $this->assertStringContainsString('مستندات بضاعة أول مدة', $message);
        $this->assertStringContainsString('تسويات جردية', $message);
        $this->assertStringContainsString('تحويلات مخزنية', $message);
    }

    public function test_close_fiscal_year_aborts_when_pre_close_backup_fails(): void
    {
        $fy = FiscalYear::create([
            'name'       => '2026',
            'start_date' => '2026-12-21',
            'end_date'   => '2026-12-31',
            'status'     => FiscalYear::STATUS_OPEN,
        ]);

        $this->postJson('/api/journal-entries', [
            'entry_date' => '2026-12-25',
            'type'       => 'journal',
            'lines'      => [
                ['account_id' => $this->treasuryAccount->id, 'debit' => 500, 'credit' => 0],
                ['account_id' => $this->incomeAccount->id, 'debit' => 0, 'credit' => 500],
            ],
        ])->assertCreated();

        $failingMock = Mockery::mock(OnlineBackupService::class)->makePartial();
        $failingMock->shouldReceive('generateFiscalYearBackup')
            ->once()
            ->andThrow(new \Exception('فشل mysqldump التجريبي'));
        $this->app->instance(OnlineBackupService::class, $failingMock);

        $this->postJson("/api/fiscal-years/{$fy->id}/close")
            ->assertStatus(500)
            ->assertJsonPath('success', false);

        $freshFy = $fy->fresh();
        $this->assertSame(FiscalYear::STATUS_OPEN, $freshFy->status);
        $this->assertNull($freshFy->closing_journal_entry_id);
        $this->assertSame(0, JournalEntry::where('type', JournalEntry::TYPE_CLOSING)->count());
    }

    public function test_fiscal_year_close_backup_protection_and_signed_download_url(): void
    {
        $dbName = config('database.connections.' . config('database.default') . '.database');
        $backupDir = storage_path('app' . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR . 'online');
        File::ensureDirectoryExists($backupDir);

        $standardFile = "{$dbName}_2099-01-01_10h00m00s.sql.gz";
        $fyCloseFile = "{$dbName}_FYCLOSE_FY999_2099-01-01_10h05m00s.sql.gz";
        $standardPath = $backupDir . DIRECTORY_SEPARATOR . $standardFile;
        $fyClosePath = $backupDir . DIRECTORY_SEPARATOR . $fyCloseFile;

        File::put($standardPath, gzencode('-- standard test dump'));
        File::put($fyClosePath, gzencode('-- fiscal year close test dump'));

        try {
            $realBackupService = new OnlineBackupService();
            $this->app->instance(OnlineBackupService::class, $realBackupService);

            $listResponse = $this->getJson('/api/backups')->assertOk();
            $backupsByName = collect($listResponse->json('data'))->keyBy('name');

            $this->assertTrue($backupsByName->has($fyCloseFile));
            $this->assertTrue($backupsByName[$fyCloseFile]['is_protected']);
            $this->assertSame('fiscal_year_close', $backupsByName[$fyCloseFile]['backup_type']);

            $this->assertTrue($backupsByName->has($standardFile));
            $this->assertFalse($backupsByName[$standardFile]['is_protected']);
            $this->assertSame('standard', $backupsByName[$standardFile]['backup_type']);

            // منع حذف نسخة إقفال السنة المالية
            $this->deleteJson('/api/backups?file_name=' . urlencode($fyCloseFile))
                ->assertStatus(422)
                ->assertJsonPath('success', false);
            $this->assertTrue(File::exists($fyClosePath));

            // رفض التحميل المباشر بدون توقيع رقمي صالح
            $this->getJson('/api/backups/download?file_name=' . urlencode($fyCloseFile))
                ->assertStatus(403)
                ->assertJsonPath('success', false);

            // توليد رابط تحميل موقّع بصيغة /backups/download?... دون تكرار /api ثم تنزيل الملف فعلياً
            $urlResponse = $this->getJson('/api/backups/download-url?file_name=' . urlencode($fyCloseFile))
                ->assertOk()
                ->assertJsonPath('success', true);

            $downloadUrl = (string) $urlResponse->json('download_url');
            $this->assertStringStartsWith('/backups/download?', $downloadUrl);

            $this->get('/api' . $downloadUrl)
                ->assertOk();

            // التأكد من عدم وجود خطأ 404 لحذف النسخة العادية
            $this->deleteJson('/api/backups?file_name=' . urlencode($standardFile))
                ->assertOk();
            $this->assertFalse(File::exists($standardPath));
        } finally {
            File::delete($standardPath);
            File::delete($fyClosePath);
        }
    }
}
