<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Sale;
use Carbon\Carbon;

/**
 * كشف حساب الموظف: مصدر واحد لشاشة الموظفين (للإدارة) وشاشة «حسابي» (للموظف نفسه).
 */
class EmployeeStatementService
{
    public function __construct(
        protected PayrollService $payrollService
    ) {
    }

    /**
     * الرصيد السابق، الحركات بالرصيد التراكمي، والملخص.
     * الرصيد الموجب = له (مستحق للموظف)، السالب = عليه (سلف).
     *
     * @return array{summary: array<string, mixed>, lines: \Illuminate\Support\Collection, pending_purchases: array<string, mixed>}
     */
    public function build(Employee $employee, ?string $fromDate = null, ?string $toDate = null): array
    {
        $fromDate = !empty($fromDate) ? Carbon::parse($fromDate)->toDateString() : null;
        $toDate = !empty($toDate) ? Carbon::parse($toDate)->toDateString() : null;

        $baseQuery = fn () => JournalEntryLine::query()
            ->where('sub_ledger_type', Employee::class)
            ->where('sub_ledger_id', $employee->id)
            ->whereHas('journalEntry');

        // الرصيد السابق لبداية الفترة
        $previousBalance = 0.0;
        if ($fromDate) {
            $previous = $baseQuery()
                ->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<', $fromDate))
                ->selectRaw('COALESCE(SUM(credit), 0) as total_credit, COALESCE(SUM(debit), 0) as total_debit')
                ->first();

            $previousBalance = round((float) $previous->total_credit - (float) $previous->total_debit, 2);
        }

        $lines = $baseQuery()
            ->with(['journalEntry.voucher', 'journalEntry.payrollRun'])
            ->whereHas('journalEntry', function ($q) use ($fromDate, $toDate) {
                if ($fromDate) {
                    $q->whereDate('entry_date', '>=', $fromDate);
                }
                if ($toDate) {
                    $q->whereDate('entry_date', '<=', $toDate);
                }
            })
            ->get()
            ->sortBy(fn (JournalEntryLine $line) => $line->journalEntry->entry_date->format('Y-m-d') . '-' . str_pad((string) $line->id, 12, '0', STR_PAD_LEFT))
            ->values();

        $running = $previousBalance;
        $totalCredit = 0.0;
        $totalDebit = 0.0;

        $rows = $lines->map(function (JournalEntryLine $line) use (&$running, &$totalCredit, &$totalDebit) {
            $entry = $line->journalEntry;
            $debit = round((float) $line->debit, 2);
            $credit = round((float) $line->credit, 2);

            $running = round($running + $credit - $debit, 2);
            $totalCredit += $credit;
            $totalDebit += $debit;

            [$kind, $description, $documentNumber] = $this->describeLine($line, $entry);

            return [
                'id'              => $line->id,
                'date'            => $entry->entry_date->format('Y-m-d'),
                'kind'            => $kind,
                'description'     => $description,
                'document_number' => $documentNumber,
                'voucher_id'      => $entry->voucher?->id,
                'debit'           => $debit,
                'credit'          => $credit,
                'balance'         => $running,
            ];
        })->values();

        return [
            'summary'           => [
                'from_date'        => $fromDate,
                'to_date'          => $toDate,
                'previous_balance' => $previousBalance,
                'total_credit'     => round($totalCredit, 2),
                'total_debit'      => round($totalDebit, 2),
                'closing_balance'  => $running,
                'current_balance'  => round((float) $employee->current_balance, 2),
            ],
            'lines'             => $rows,
            // مشتريات الموظف بانتظار الخصم من الراتب (للعرض فقط، لا تدخل في رصيد الكشف أعلاه)
            'pending_purchases' => $this->payrollService->pendingPurchases($employee),
        ];
    }

    /**
     * فاتورة واحدة من مشتريات الموظف بأصنافها. تُرفض أي فاتورة لا تخص العميل المرتبط به
     * بنفس رد الفاتورة غير الموجودة، حتى لا يُستدل على فواتير الآخرين من الرقم.
     */
    public function purchaseInvoice(Employee $employee, int $saleId): Sale
    {
        $sale = Sale::query()
            ->confirmed()
            // موظف بلا عميل مرتبط تصبح قيمته 0 فلا يطابق أي فاتورة
            ->where('customer_id', (int) $employee->customer_id)
            // الصنف أو الوحدة المحذوفان لاحقاً يبقى اسمهما ظاهراً في الفاتورة القديمة
            ->with([
                'items.item'          => fn ($q) => $q->withTrashed(),
                'items.itemUnit'      => fn ($q) => $q->withTrashed(),
                'items.itemUnit.unit' => fn ($q) => $q->withTrashed(),
            ])
            ->find($saleId);

        abort_if(!$sale, 404, 'الفاتورة غير موجودة ضمن المشتريات.');

        return $sale;
    }

    /**
     * اشتقاق نوع الحركة وبيانها ورقم مستندها من مصدرها (رصيد افتتاحي، ترحيل راتب، سند، قيد)
     *
     * @return array{0: string, 1: string, 2: ?string}
     */
    private function describeLine(JournalEntryLine $line, JournalEntry $entry): array
    {
        if ($entry->type === JournalEntry::TYPE_OPENING_BALANCE) {
            return ['opening', 'رصيد افتتاحي', null];
        }

        if ($entry->payrollRun) {
            // السطر المدين داخل قيد الترحيل هو خصم مشتريات الموظف من راتبه
            if ((float) $line->debit > 0) {
                return ['purchases', 'خصم مشتريات من راتب شهر ' . $entry->payrollRun->period_label, $entry->entry_number];
            }

            return ['salary', 'راتب شهر ' . $entry->payrollRun->period_label, $entry->entry_number];
        }

        if ($entry->voucher) {
            $voucher = $entry->voucher;
            $isPayment = $voucher->voucher_type === 'payment';
            $fallback = $isPayment ? 'صرف' : 'استرداد';

            return [
                $isPayment ? 'payment' : 'receipt',
                !empty($voucher->notes) ? $voucher->notes : $fallback,
                $voucher->voucher_number,
            ];
        }

        return ['journal', $line->line_notes ?: ($entry->notes ?: 'قيد يومية'), $entry->entry_number];
    }
}
