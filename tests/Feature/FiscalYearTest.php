<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Treasury;
use App\Models\User;
use App\Services\LicenseService;
use App\Services\SubLedgerOpeningBalanceService;
use Carbon\Carbon;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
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
    }
}
