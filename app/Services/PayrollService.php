<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Bank;
use App\Models\CostCenter;
use App\Models\Employee;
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
 */
class PayrollService
{
    public function __construct(
        protected JournalEntryService $journalEntryService,
        protected VoucherService $voucherService
    ) {
    }

    /**
     * معاينة ترحيل شهر: الموظفون النشطون برواتبهم وأرصدتهم الحالية والصافي المتوقع بعد الترحيل
     */
    public function preview(string $period): array
    {
        $existingRun = PayrollRun::where('period', $period)->first();

        $employees = Employee::query()
            ->active()
            ->with('costCenter:id,name')
            ->orderBy('name')
            ->get()
            ->map(function (Employee $employee) {
                $salary = round((float) $employee->basic_salary, 2);
                $balance = round((float) $employee->current_balance, 2);

                return [
                    'employee_id'      => $employee->id,
                    'name'             => $employee->name,
                    'job_title'        => $employee->job_title,
                    'cost_center_id'   => $employee->cost_center_id,
                    'cost_center_name' => $employee->costCenter?->name,
                    'basic_salary'     => $salary,
                    'current_balance'  => $balance,
                    'net_after_run'    => round($balance + $salary, 2),
                ];
            })
            ->values();

        return [
            'period'         => $period,
            'already_posted' => $existingRun !== null,
            'run_id'         => $existingRun?->id,
            'employees'      => $employees,
            'total_salaries' => round((float) $employees->sum('basic_salary'), 2),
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

            $lines = collect($data['lines'])
                ->map(fn ($line) => [
                    'employee_id' => (int) $line['employee_id'],
                    'amount'      => round((float) $line['amount'], 2),
                ])
                ->filter(fn ($line) => $line['amount'] > 0)
                ->values();

            if ($lines->isEmpty()) {
                throw ValidationException::withMessages([
                    'lines' => ['إجمالي الرواتب صفر؛ لا يوجد ما يُرحَّل.'],
                ]);
            }

            $employees = Employee::whereIn('id', $lines->pluck('employee_id'))->get()->keyBy('id');
            $this->assertEmployeesHaveCostCenters($employees);

            $periodLabel = $this->periodLabel($data['period']);
            $total = round((float) $lines->sum('amount'), 2);

            // سطر مدين لمصروف الأجور لكل فرع (مركز تكلفة) حسب موظفيه
            $journalLines = $lines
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
                    'employee_id'    => $line['employee_id'],
                    'cost_center_id' => $employees[$line['employee_id']]->cost_center_id,
                    'amount'         => $line['amount'],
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

    protected function periodLabel(string $period): string
    {
        [$year, $month] = array_pad(explode('-', $period), 2, '');

        return "{$month}/{$year}";
    }
}
