<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Bank;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PayrollRun;
use App\Models\Treasury;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * خدمة رواتب الموظفين المبسّطة:
 * - ترحيل رواتب الشهر: مدين مصروف الأجور (4104) لكل فرع / دائن حساب الموظفين (2104) لكل موظف.
 * - إلغاء الترحيل: عكس القيد بالكامل ثم الحذف الناعم.
 * - الصرف الجماعي: سند صرف مؤكد لكل موظف عبر VoucherService (نفس منطق السندات العادية).
 * - خصم مشتريات الموظف: رصيد العميل المرتبط بالموظف حتى تاريخ الترحيل يُخصم ضمن قيد الترحيل نفسه
 *   (مدين حساب الموظفين 2104 / دائن حساب العملاء) فيُعكس تلقائياً عند إلغاء الترحيل.
 */
class PayrollService
{
    public function __construct(
        protected JournalEntryService $journalEntryService,
        protected VoucherService $voucherService
    ) {
    }

    /**
     * معاينة ترحيل شهر: الموظفون النشطون برواتبهم وأرصدتهم الحالية والصافي المتوقع بعد الترحيل.
     * الشهر المرحّل يُعرض من أسطر الترحيل نفسها: موظفوه ومبالغه المرحّلة ولو أُوقف الموظف أو حُذف بعدها.
     */
    public function preview(string $period, ?string $runDate = null): array
    {
        $existingRun = PayrollRun::where('period', $period)->first();
        $postedAmounts = $existingRun?->lines()->pluck('amount', 'employee_id');
        $asOfDate = $runDate ?: $this->periodEndDate($period);

        $employees = Employee::query()
            ->when(
                $existingRun,
                fn ($query) => $query->withTrashed()->whereIn('id', $postedAmounts->keys()),
                fn ($query) => $query->active()
            )
            ->with(['costCenter:id,name', 'customer:id,name,current_balance'])
            ->orderBy('name')
            ->get()
            ->map(function (Employee $employee) use ($asOfDate, $existingRun, $postedAmounts) {
                $salary = round((float) $employee->basic_salary, 2);
                $balance = round((float) $employee->current_balance, 2);
                $purchasesDue = $employee->customer ? $this->purchasesDueAsOf($employee->customer, $asOfDate) : 0.00;

                return [
                    'employee_id'      => $employee->id,
                    'name'             => $employee->name,
                    'job_title'        => $employee->job_title,
                    'cost_center_id'   => $employee->cost_center_id,
                    'cost_center_name' => $employee->costCenter?->name,
                    'customer_id'      => $employee->customer_id,
                    'customer_name'    => $employee->customer?->name,
                    'basic_salary'     => $salary,
                    // المبلغ المرحّل فعلاً لهذا الشهر (null قبل الترحيل)
                    'posted_amount'    => $existingRun ? round((float) $postedAmounts[$employee->id], 2) : null,
                    'current_balance'  => $balance,
                    'purchases_due'    => $purchasesDue,
                    // الشهر المرحّل: راتبه وخصم مشترياته أصبحا ضمن الرصيد الحالي فلا يُحسبان مرة ثانية
                    'net_after_run'    => $existingRun
                        ? $employee->netAfterPayroll(0.00, 0.00)
                        : $employee->netAfterPayroll($salary, $purchasesDue),
                ];
            })
            ->values();

        return [
            'period'          => $period,
            'as_of_date'      => $asOfDate,
            'already_posted'  => $existingRun !== null,
            'run_id'          => $existingRun?->id,
            'employees'       => $employees,
            'total_salaries'  => round((float) $employees->sum($existingRun ? 'posted_amount' : 'basic_salary'), 2),
            'total_purchases' => round((float) $employees->sum('purchases_due'), 2),
        ];
    }

    /**
     * ترحيل رواتب شهر واحد بقيد واحد متوازن
     */
    public function run(array $data, int $userId): PayrollRun
    {
        return DB::transaction(function () use ($data, $userId) {
            // قفل الحساب التجميعي للموظفين كمفتاح تزامن يمنع ترحيل الشهر نفسه مرتين بالضغط المزدوج
            $payrollAccount = Account::where('code', Account::CODE_EMPLOYEE_PAYROLL)->lockForUpdate()->firstOrFail();
            $expenseAccount = Account::where('code', Account::CODE_EMPLOYEE_EXPENSES)->firstOrFail();

            if (PayrollRun::where('period', $data['period'])->exists()) {
                throw ValidationException::withMessages([
                    'period' => ['تم ترحيل رواتب هذا الشهر مسبقاً. ألغِ الترحيل السابق أولاً إن أردت إعادة ترحيله.'],
                ]);
            }

            $requestedLines = collect($data['lines'])
                ->map(fn ($line) => [
                    'employee_id' => (int) $line['employee_id'],
                    'amount'      => round((float) $line['amount'], 2),
                ]);

            $employees = Employee::whereIn('id', $requestedLines->pluck('employee_id'))->get()->keyBy('id');

            // قفل العملاء المرتبطين ثم احتساب مشترياتهم حتى تاريخ الترحيل في السيرفر (لا نعتمد قيمة الواجهة)
            $customers = Customer::whereIn('id', $employees->pluck('customer_id')->filter()->unique())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lines = $requestedLines
                ->map(function ($line) use ($employees, $customers, $data) {
                    $customer = $customers[$employees[$line['employee_id']]->customer_id ?? 0] ?? null;
                    $line['purchases_deduction'] = $customer ? $this->purchasesDueAsOf($customer, $data['run_date']) : 0.00;

                    return $line;
                })
                // يبقى السطر إذا كان له راتب أو مشتريات تُخصم (موظف راتبه صفر وعليه مشتريات)
                ->filter(fn ($line) => $line['amount'] > 0 || $line['purchases_deduction'] > 0)
                ->values();

            if ($lines->isEmpty()) {
                throw ValidationException::withMessages([
                    'lines' => ['إجمالي الرواتب صفر؛ لا يوجد ما يُرحَّل.'],
                ]);
            }

            $this->assertEmployeesHaveCostCenters($employees->only($lines->pluck('employee_id')->all()));

            $periodLabel = $this->periodLabel($data['period']);
            $total = round((float) $lines->sum('amount'), 2);

            // سطر مدين لمصروف الأجور لكل فرع (مركز تكلفة) حسب موظفيه
            $journalLines = $lines
                ->filter(fn ($line) => $line['amount'] > 0)
                ->groupBy(fn ($line) => (string) ($employees[$line['employee_id']]->cost_center_id ?? ''))
                ->map(fn (Collection $group, string $costCenterId) => [
                    'account_id'      => $expenseAccount->id,
                    'cost_center_id'  => $costCenterId !== '' ? (int) $costCenterId : null,
                    'debit'           => round((float) $group->sum('amount'), 2),
                    'credit'          => 0.00,
                    'line_notes'      => "مصروف رواتب شهر {$periodLabel}",
                    'sub_ledger_type' => null,
                    'sub_ledger_id'   => null,
                ])
                ->values()
                ->all();

            // سطر دائن لكل موظف على حسابه المساعد
            foreach ($lines as $line) {
                $employee = $employees[$line['employee_id']];

                if ($line['amount'] <= 0) {
                    continue;
                }

                $journalLines[] = [
                    'account_id'      => $payrollAccount->id,
                    'cost_center_id'  => $employee->cost_center_id,
                    'debit'           => 0.00,
                    'credit'          => $line['amount'],
                    'line_notes'      => "راتب شهر {$periodLabel}",
                    'sub_ledger_type' => Employee::class,
                    'sub_ledger_id'   => $employee->id,
                ];
            }

            // خصم مشتريات الموظف: مدين حساب الموظف / دائن حساب العميل المرتبط به
            $deductionLines = $lines->filter(fn ($line) => $line['purchases_deduction'] > 0);

            if ($deductionLines->isNotEmpty()) {
                $customersAccount = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();

                foreach ($deductionLines as $line) {
                    $employee = $employees[$line['employee_id']];

                    $journalLines[] = [
                        'account_id'      => $payrollAccount->id,
                        'cost_center_id'  => $employee->cost_center_id,
                        'debit'           => $line['purchases_deduction'],
                        'credit'          => 0.00,
                        'line_notes'      => "خصم مشتريات من راتب شهر {$periodLabel}",
                        'sub_ledger_type' => Employee::class,
                        'sub_ledger_id'   => $employee->id,
                    ];

                    $journalLines[] = [
                        'account_id'      => $customersAccount->id,
                        'cost_center_id'  => $employee->cost_center_id,
                        'debit'           => 0.00,
                        'credit'          => $line['purchases_deduction'],
                        'line_notes'      => "سداد مشتريات الموظف {$employee->name} بالخصم من راتب شهر {$periodLabel}",
                        'sub_ledger_type' => Customer::class,
                        'sub_ledger_id'   => $employee->customer_id,
                    ];
                }
            }

            $journalEntry = $this->journalEntryService->createEntry([
                'entry_date' => $data['run_date'],
                'type'       => 'journal',
                'notes'      => "ترحيل رواتب شهر {$periodLabel}" . (!empty($data['notes']) ? ' - ' . $data['notes'] : ''),
                'user_id'    => $userId,
                'lines'      => $journalLines,
            ]);

            $run = PayrollRun::create([
                'period'           => $data['period'],
                'run_date'         => $data['run_date'],
                'total_amount'     => $total,
                'journal_entry_id' => $journalEntry->id,
                'user_id'          => $userId,
                'notes'            => $data['notes'] ?? null,
            ]);

            foreach ($lines as $line) {
                $run->lines()->create([
                    'employee_id'         => $line['employee_id'],
                    'cost_center_id'      => $employees[$line['employee_id']]->cost_center_id,
                    'amount'              => $line['amount'],
                    'purchases_deduction' => $line['purchases_deduction'],
                ]);
            }

            return $run->load(['lines.employee', 'lines.costCenter', 'journalEntry', 'user']);
        });
    }

    /**
     * إلغاء ترحيل شهر: عكس قيده بالكامل ثم الحذف الناعم للترحيل
     */
    public function cancel(PayrollRun $run): void
    {
        DB::transaction(function () use ($run) {
            $journalEntry = $run->journalEntry;

            if ($journalEntry) {
                $this->journalEntryService->deleteEntry($journalEntry, false, true);
            }

            $run->delete();
        });
    }

    /**
     * صرف جماعي للرواتب: سند صرف مؤكد لكل موظف، كلها في عملية واحدة (إما تنجح كلها أو لا شيء)
     *
     * @return Collection<int, Voucher>
     */
    public function bulkPay(array $data, User $user): Collection
    {
        return DB::transaction(function () use ($data, $user) {
            $payrollAccount = Account::where('code', Account::CODE_EMPLOYEE_PAYROLL)->firstOrFail();
            $fundAccountId = $this->resolveFundAccountId($data);

            $employees = Employee::whereIn('id', collect($data['items'])->pluck('employee_id'))->get()->keyBy('id');
            $this->assertEmployeesHaveCostCenters($employees, $user);

            $scopedCostCenterId = $user->scopedCostCenterId() ? $user->resolveDefaultCostCenterId() : null;
            $baseNote = !empty($data['notes']) ? $data['notes'] : 'صرف راتب';

            $vouchers = collect();

            foreach ($data['items'] as $item) {
                $employee = $employees[(int) $item['employee_id']];

                $vouchers->push($this->voucherService->createVoucher([
                    'voucher_type'    => 'payment',
                    'status'          => Voucher::STATUS_CONFIRMED,
                    'account_id'      => $payrollAccount->id,
                    'cost_center_id'  => $scopedCostCenterId ?? $employee->cost_center_id,
                    'sub_ledger_type' => Employee::class,
                    'sub_ledger_id'   => $employee->id,
                    'payment_method'  => $data['payment_method'],
                    'fund_account_id' => $fundAccountId,
                    'treasury_id'     => $data['payment_method'] === 'cash' ? $data['treasury_id'] : null,
                    'bank_id'         => $data['payment_method'] === 'bank' ? $data['bank_id'] : null,
                    'amount'          => round((float) $item['amount'], 2),
                    'voucher_date'    => $data['voucher_date'],
                    'notes'           => "{$baseNote} - {$employee->name}",
                ], $user->id));
            }

            return $vouchers;
        });
    }

    /**
     * عند وجود مراكز تكلفة نشطة يجب أن يكون لكل موظف فرع (نفس سياسة إلزام مركز التكلفة في السندات)
     */
    protected function assertEmployeesHaveCostCenters(Collection $employees, ?User $user = null): void
    {
        if ($user && $user->scopedCostCenterId()) {
            return;
        }

        if (!CostCenter::hasActiveLeafCenters()) {
            return;
        }

        $missing = $employees->filter(fn (Employee $e) => empty($e->cost_center_id))->pluck('name');

        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages([
                'cost_center_id' => ['يجب تحديد الفرع (مركز التكلفة) للموظفين التاليين أولاً: ' . $missing->implode('، ')],
            ]);
        }
    }

    protected function resolveFundAccountId(array $data): int
    {
        if ($data['payment_method'] === 'cash') {
            $treasury = Treasury::findOrFail($data['treasury_id']);

            return (int) ($treasury->account_id ?: Account::where('code', Account::CODE_TREASURY)->value('id'));
        }

        $bank = Bank::findOrFail($data['bank_id']);

        return (int) ($bank->account_id ?: Account::where('code', Account::CODE_BANKS)->value('id'));
    }

    /**
     * مشتريات الموظف بانتظار الخصم من الراتب (للعرض فقط، بلا أي أثر محاسبي):
     * حركات العميل المرتبط بعد آخر سطر خصم من ترحيل رواتب، برصيد تراكمي يبدأ من الرصيد المرحَّل
     * وينتهي دائماً عند الرصيد الحالي للعميل (وهو ما سيُخصم في الترحيل القادم).
     */
    public function pendingPurchases(Employee $employee): array
    {
        $customer = $employee->customer;

        if (!$customer) {
            return [
                'customer_id'     => null,
                'customer_name'   => null,
                'since_date'      => null,
                'carried_balance' => 0.00,
                'lines'           => [],
                'pending_amount'  => 0.00,
            ];
        }

        $customerLines = fn () => JournalEntryLine::query()
            ->where('sub_ledger_type', Customer::class)
            ->where('sub_ledger_id', $customer->id)
            ->whereHas('journalEntry');

        // آخر سطر خصم من الراتب: سطر دائن على العميل داخل قيد ترحيل رواتب (الأحدث تاريخاً ثم إدخالاً)
        $lastDeduction = $customerLines()
            ->where('credit', '>', 0)
            ->whereHas('journalEntry.payrollRun')
            ->with('journalEntry:id,entry_date')
            ->get()
            ->sortByDesc(fn (JournalEntryLine $line) => $line->journalEntry->entry_date->format('Y-m-d') . '-' . str_pad((string) $line->id, 12, '0', STR_PAD_LEFT))
            ->first();

        $sinceDate = $lastDeduction?->journalEntry->entry_date->format('Y-m-d');

        $lines = $customerLines()
            ->when($lastDeduction, function ($query) use ($sinceDate, $lastDeduction) {
                $query->where(function ($q) use ($sinceDate, $lastDeduction) {
                    $q->whereHas('journalEntry', fn ($e) => $e->whereDate('entry_date', '>', $sinceDate))
                      ->orWhere(function ($same) use ($sinceDate, $lastDeduction) {
                          $same->whereHas('journalEntry', fn ($e) => $e->whereDate('entry_date', '=', $sinceDate))
                               ->where('id', '>', $lastDeduction->id);
                      });
                });
            })
            ->with(['journalEntry.sale:id,journal_entry_id,invoice_type,invoice_number', 'journalEntry.voucher:id,journal_entry_id,voucher_type,voucher_number,notes', 'journalEntry.payrollRun:id,journal_entry_id,period'])
            ->get()
            ->sortBy(fn (JournalEntryLine $line) => $line->journalEntry->entry_date->format('Y-m-d') . '-' . str_pad((string) $line->id, 12, '0', STR_PAD_LEFT))
            ->values();

        $currentBalance = round((float) $customer->current_balance, 2);
        $pendingEffect = round((float) $lines->sum(fn (JournalEntryLine $line) => (float) $line->debit - (float) $line->credit), 2);

        // الرصيد المرحَّل = الرصيد الحالي ناقص أثر الحركات المعروضة، فيتطابق المجموع دائماً مع رصيد العميل
        $carriedBalance = round($currentBalance - $pendingEffect, 2);
        $running = $carriedBalance;

        $rows = $lines->map(function (JournalEntryLine $line) use (&$running) {
            $debit = round((float) $line->debit, 2);
            $credit = round((float) $line->credit, 2);
            $running = round($running + $debit - $credit, 2);

            [$kind, $description, $documentNumber] = $this->describeCustomerLine($line, $line->journalEntry);

            return [
                'id'              => $line->id,
                'date'            => $line->journalEntry->entry_date->format('Y-m-d'),
                'kind'            => $kind,
                'description'     => $description,
                'document_number' => $documentNumber,
                'sale_id'         => $line->journalEntry->sale?->id,
                'voucher_id'      => $line->journalEntry->voucher?->id,
                'debit'           => $debit,
                'credit'          => $credit,
                'balance'         => $running,
            ];
        })->values();

        return [
            'customer_id'     => $customer->id,
            'customer_name'   => $customer->name,
            'since_date'      => $sinceDate,
            'carried_balance' => $carriedBalance,
            'lines'           => $rows,
            'pending_amount'  => round(max(0.0, $currentBalance), 2),
        ];
    }

    /**
     * نوع ووصف ورقم مستند حركة العميل في قسم المشتريات المعلقة
     */
    protected function describeCustomerLine(JournalEntryLine $line, JournalEntry $entry): array
    {
        if ($entry->type === JournalEntry::TYPE_OPENING_BALANCE) {
            return ['opening', 'رصيد افتتاحي للعميل', null];
        }

        if ($entry->sale) {
            $isReturn = $entry->sale->invoice_type === 'return';

            return [
                $isReturn ? 'return' : 'sale',
                $isReturn ? 'مرتجع مبيعات' : 'فاتورة مبيعات آجلة',
                $entry->sale->invoice_number,
            ];
        }

        if ($entry->voucher) {
            $isReceipt = $entry->voucher->voucher_type === 'receipt';

            return [
                $isReceipt ? 'receipt' : 'payment',
                !empty($entry->voucher->notes) ? $entry->voucher->notes : ($isReceipt ? 'سداد نقدي من الموظف' : 'سند صرف'),
                $entry->voucher->voucher_number,
            ];
        }

        if ($entry->payrollRun) {
            return ['deduction', 'خصم من راتب شهر ' . $this->periodLabel($entry->payrollRun->period), $entry->entry_number];
        }

        return ['journal', $line->line_notes ?: ($entry->notes ?: 'قيد يومية'), $entry->entry_number];
    }

    /**
     * مشتريات الموظف المستحقة للخصم: رصيد العميل المرتبط حتى تاريخ معيّن (مدين − دائن)،
     * بحد أقصى رصيده الحالي (حتى لا يُخصم ما سُدِّد لاحقاً) وبحد أدنى صفر.
     */
    protected function purchasesDueAsOf(Customer $customer, string $asOfDate): float
    {
        $asOfBalance = (float) JournalEntryLine::query()
            ->where('sub_ledger_type', Customer::class)
            ->where('sub_ledger_id', $customer->id)
            ->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<=', $asOfDate))
            ->selectRaw('COALESCE(SUM(debit - credit), 0) as balance')
            ->value('balance');

        return round(max(0.0, min($asOfBalance, (float) $customer->current_balance)), 2);
    }

    /**
     * آخر يوم في شهر الترحيل (Y-m-d) كتاريخ افتراضي لاحتساب المشتريات في المعاينة
     */
    protected function periodEndDate(string $period): string
    {
        return \Carbon\Carbon::createFromFormat('Y-m-d', $period . '-01')->endOfMonth()->format('Y-m-d');
    }

    protected function periodLabel(string $period): string
    {
        [$year, $month] = array_pad(explode('-', $period), 2, '');

        return "{$month}/{$year}";
    }
}
