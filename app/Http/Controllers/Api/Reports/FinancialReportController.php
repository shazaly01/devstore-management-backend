<?php

namespace App\Http\Controllers\Api\Reports;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\Account;
use App\Models\Bank;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\SalesRepresentative;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Treasury;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FinancialReportController extends Controller
{
    /**
     * 1. كشف الحساب التفصيلي / دفتر الأستاذ العام (Account Ledger)
     * عرض حركة حساب معين (أو حساب أب تجميعي بكل فروعه) مع احتساب الرصيد الافتتاحي المرحل ما قبل الفترة
     */
    public function accountLedger(Request $request): JsonResponse
    {
        $request->validate([
            'account_id' => ['required', 'exists:accounts,id'],
        ]);

        $fiscalYear = $this->resolveOptionalFiscalYear($request);
        $fiscalYearId = $fiscalYear?->id;
        $costCenterIds = $this->resolveOptionalCostCenterIds($request);

        $accountId = (int) $request->account_id;
        $fromDate = $request->from_date ? Carbon::parse($request->from_date)->startOfDay() : null;
        $toDate = $request->to_date ? Carbon::parse($request->to_date)->endOfDay() : null;
        $openingCutoff = $this->resolveOpeningCutoffDate($fromDate, $fiscalYear);

        $allAccounts = Account::all()->keyBy('id');
        /** @var Account $account */
        $account = $allAccounts->get($accountId) ?? Account::findOrFail($accountId);
        $targetAccountIds = $this->collectDescendantAccountIds($account->id, $allAccounts);
        $isParentAccount = count($targetAccountIds) > 1;
        $isDebitNature = $this->isAccountDebitNature($account);

        // أ: احتساب الرصيد الافتتاحي المرحل ما قبل تاريخ البداية (بدون حصر بالسنة المالية لضمان الترحيل التلقائي)
        if ($openingCutoff !== null) {
            $openingTotals = JournalEntryLine::query()
                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->whereNull('journal_entries.deleted_at')
                ->whereIn('journal_entry_lines.account_id', $targetAccountIds)
                ->when($costCenterIds, fn ($q) => $this->applyCostCenterEntryScope($q, $costCenterIds))
                ->whereDate('journal_entries.entry_date', '<', $openingCutoff->toDateString())
                ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
                ->first();

            $openingDebit = (float) ($openingTotals->total_debit ?? 0);
            $openingCredit = (float) ($openingTotals->total_credit ?? 0);
            $openingBalance = $isDebitNature ? ($openingDebit - $openingCredit) : ($openingCredit - $openingDebit);
        } else {
            $openingBalance = 0.00;
        }

        // ب: جلب الحركات داخل النطاق الزمني مع تأمين الحذف الناعم على رأس القيد
        $linesQuery = JournalEntryLine::with(['journalEntry', 'costCenter', 'account'])
            ->whereIn('journal_entry_lines.account_id', $targetAccountIds)
            ->when($costCenterIds, fn ($q) => $this->applyCostCenterEntryScope($q, $costCenterIds))
            ->whereHas('journalEntry', function ($q) use ($fromDate, $toDate, $fiscalYearId) {
                if ($fiscalYearId) $q->where('fiscal_year_id', $fiscalYearId);
                if ($fromDate) $q->whereDate('entry_date', '>=', $fromDate->toDateString());
                if ($toDate) $q->whereDate('entry_date', '<=', $toDate->toDateString());
            });

        $lines = $linesQuery->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->whereNull('journal_entries.deleted_at')
            ->orderBy('journal_entries.entry_date', 'asc')
            ->orderBy('journal_entry_lines.id', 'asc')
            ->select('journal_entry_lines.*')
            ->get();

        $runningBalance = $openingBalance;
        $totalPeriodDebit = 0.00;
        $totalPeriodCredit = 0.00;
        $reportLines = [];

        foreach ($lines as $line) {
            $debit = (float) $line->debit;
            $credit = (float) $line->credit;

            $totalPeriodDebit += $debit;
            $totalPeriodCredit += $credit;

            if ($isDebitNature) {
                $runningBalance += ($debit - $credit);
            } else {
                $runningBalance += ($credit - $debit);
            }

            $reportLines[] = [
                'id'               => $line->id,
                'entry_id'         => $line->journal_entry_id,
                'entry_number'     => $line->journalEntry->entry_number ?? null,
                'entry_date'       => $line->journalEntry->entry_date ? $line->journalEntry->entry_date->format('Y-m-d') : null,
                'entry_type'       => $line->journalEntry->type ?? null,
                'account_id'       => $line->account_id,
                'account_code'     => $line->account?->code,
                'account_name'     => $line->account?->name,
                'line_notes'       => $line->line_notes ?? $line->journalEntry->notes ?? null,
                'cost_center_id'   => $line->cost_center_id,
                'cost_center_name' => $line->costCenter?->name,
                'debit'            => $debit,
                'credit'           => $credit,
                'running_balance'  => round($runningBalance, 2),
            ];
        }

        $summaryData = [
            'account_id'          => $account->id,
            'account_name'        => $account->name,
            'account_code'        => $account->code,
            'is_parent'           => $isParentAccount,
            'nature'              => $isDebitNature ? 'debit' : 'credit',
            'nature_lbl'          => $isDebitNature ? 'مدين' : 'دائن',
            'opening_balance'     => round($openingBalance, 2),
            'total_period_debit'  => round($totalPeriodDebit, 2),
            'total_period_credit' => round($totalPeriodCredit, 2),
            'closing_balance'     => round($runningBalance, 2),
        ];

        return response()->json([
            'success'      => true,
            'data'         => $reportLines,
            'grandSummary' => $summaryData,
            'meta'         => $summaryData,
        ]);
    }

    /**
     * 2. كشف حساب الكيانات المساعدة (Sub-Ledger Statement)
     */
    public function subLedgerStatement(Request $request): JsonResponse
    {
        $request->validate([
            'sub_ledger_type' => ['required', 'string'],
            'sub_ledger_id'   => ['required', 'integer'],
        ]);

        $fiscalYear = $this->resolveOptionalFiscalYear($request);
        $fiscalYearId = $fiscalYear?->id;
        $costCenterIds = $this->resolveOptionalCostCenterIds($request);

        $type = $this->normalizeSubLedgerType((string) $request->sub_ledger_type);
        $id = (int) $request->sub_ledger_id;

        // قفل الوصول لكشوف حسابات الخزائن والبنوك والمخازن بالمعرّف المقيّد به المستخدم
        $this->assertUserCanAccessSubLedgerEntity($request, $type, $id);

        $isBranchPhysicalEntity = in_array($type, [Treasury::class, Bank::class, Store::class], true);
        $effectiveCostCenterIds = $isBranchPhysicalEntity ? null : $costCenterIds;

        $fromDate = $request->from_date ? Carbon::parse($request->from_date)->startOfDay() : null;
        $toDate = $request->to_date ? Carbon::parse($request->to_date)->endOfDay() : null;
        $openingCutoff = $this->resolveOpeningCutoffDate($fromDate, $fiscalYear);

        $isDebitNature = $this->isSubLedgerDebitNature($type);

        if ($openingCutoff !== null) {
            $openingTotals = JournalEntryLine::query()
                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->whereNull('journal_entries.deleted_at')
                ->where('journal_entry_lines.sub_ledger_type', $type)
                ->where('journal_entry_lines.sub_ledger_id', $id)
                ->when($effectiveCostCenterIds, fn ($q) => $this->applyCostCenterEntryScope($q, $effectiveCostCenterIds))
                ->whereDate('journal_entries.entry_date', '<', $openingCutoff->toDateString())
                ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
                ->first();

            $openingDebit = (float) ($openingTotals->total_debit ?? 0);
            $openingCredit = (float) ($openingTotals->total_credit ?? 0);
            $openingBalance = $isDebitNature ? ($openingDebit - $openingCredit) : ($openingCredit - $openingDebit);
        } else {
            $openingBalance = 0.00;
        }

        $linesQuery = JournalEntryLine::with([
            'journalEntry.lines.account',
            'account',
            'costCenter',
            'journalEntry.sale',
            'journalEntry.purchase',
            'journalEntry.voucher'
        ])
        ->where('sub_ledger_type', $type)
        ->where('sub_ledger_id', $id)
        ->when($effectiveCostCenterIds, fn ($q) => $this->applyCostCenterEntryScope($q, $effectiveCostCenterIds))
        ->whereHas('journalEntry', function ($q) use ($fromDate, $toDate, $fiscalYearId) {
            if ($fiscalYearId) $q->where('fiscal_year_id', $fiscalYearId);
            if ($fromDate) $q->whereDate('entry_date', '>=', $fromDate->toDateString());
            if ($toDate) $q->whereDate('entry_date', '<=', $toDate->toDateString());
        });

        $lines = $linesQuery->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->whereNull('journal_entries.deleted_at')
            ->orderBy('journal_entries.entry_date', 'asc')
            ->orderBy('journal_entry_lines.id', 'asc')
            ->select('journal_entry_lines.*')
            ->get();

        $runningBalance = $openingBalance;
        $totalPeriodDebit = 0.00;
        $totalPeriodCredit = 0.00;
        $reportLines = [];

        foreach ($lines as $line) {
            $debit = (float) $line->debit;
            $credit = (float) $line->credit;

            $totalPeriodDebit += $debit;
            $totalPeriodCredit += $credit;

            if ($isDebitNature) {
                $runningBalance += ($debit - $credit);
            } else {
                $runningBalance += ($credit - $debit);
            }

            $counterpartAccountName = null;
            if ($line->journalEntry && $line->journalEntry->lines) {
                $isCurrentLineDebit = $debit > 0;

                $oppositeLines = $line->journalEntry->lines->filter(function ($entryLine) use ($isCurrentLineDebit) {
                    return $isCurrentLineDebit ? (float)$entryLine->credit > 0 : (float)$entryLine->debit > 0;
                });

                if ($oppositeLines->isNotEmpty()) {
                    $operationalLines = $oppositeLines->filter(function ($oppLine) {
                        $code = $oppLine->account->code ?? '';
                        return !in_array($code, [Account::CODE_INVENTORY, Account::CODE_COGS]);
                    });

                    $finalOppositeLines = $operationalLines->isNotEmpty() ? $operationalLines : $oppositeLines;

                    $accountWeights = [];
                    foreach ($finalOppositeLines as $oppLine) {
                        $accName = $oppLine->account->name ?? null;
                        if ($accName) {
                            $value = $isCurrentLineDebit ? (float)$oppLine->credit : (float)$oppLine->debit;
                            $accountWeights[$accName] = ($accountWeights[$accName] ?? 0) + $value;
                        }
                    }

                    if (!empty($accountWeights)) {
                        arsort($accountWeights);
                        $counterpartAccountName = key($accountWeights);
                    }
                } else {
                    $otherLine = $line->journalEntry->lines->filter(fn($el) => $el->id !== $line->id)->first();
                    $counterpartAccountName = $otherLine->account->name ?? ($line->account->name ?? null);
                }
            } else {
                $counterpartAccountName = $line->account->name ?? null;
            }

            if ($counterpartAccountName) {
                $counterpartAccountName = trim($counterpartAccountName);

                if (str_contains($counterpartAccountName, 'إيرادات') || str_contains($counterpartAccountName, 'مبيعات')) {
                    $counterpartAccountName = 'المبيعات';
                } elseif (str_contains($counterpartAccountName, 'المصروفات') || str_contains($counterpartAccountName, 'مصروفات')) {
                    $counterpartAccountName = 'مصروفات تشغيلية';
                } elseif (str_contains($counterpartAccountName, 'المخزون')) {
                    $counterpartAccountName = 'المخزون الرئيسي';
                } elseif (str_contains($counterpartAccountName, 'الخزائن') || str_contains($counterpartAccountName, 'الخزينة')) {
                    $counterpartAccountName = 'الخزينة الرئيسية';
                } elseif (str_contains($counterpartAccountName, 'البنوك') || str_contains($counterpartAccountName, 'المصارف')) {
                    $counterpartAccountName = 'البنوك';
                } elseif (str_contains($counterpartAccountName, 'العملاء')) {
                    $counterpartAccountName = 'العملاء';
                } elseif (str_contains($counterpartAccountName, 'الموردين')) {
                    $counterpartAccountName = 'الموردين';
                } else {
                    $counterpartAccountName = preg_replace('/^حساب\s+/u', '', $counterpartAccountName);
                    $counterpartAccountName = preg_replace('/\s+الرئيسي$/u', '', $counterpartAccountName);
                    $counterpartAccountName = preg_replace('/\s+الإجمالي$/u', '', $counterpartAccountName);
                    $counterpartAccountName = preg_replace('/\s+الشامل$/u', '', $counterpartAccountName);
                    $counterpartAccountName = preg_replace('/\s+المساعد$/u', '', $counterpartAccountName);
                }
            }

            $sourceType = null;
            $sourceId = null;

            if ($line->journalEntry) {
                if ($line->journalEntry->sale) {
                    $sourceType = 'sale';
                    $sourceId = $line->journalEntry->sale->id;
                } elseif ($line->journalEntry->purchase) {
                    $sourceType = 'purchase';
                    $sourceId = $line->journalEntry->purchase->id;
                } elseif ($line->journalEntry->voucher) {
                    $sourceType = $line->journalEntry->voucher->voucher_type;
                    $sourceId = $line->journalEntry->voucher->id;
                }
            }

            $reportLines[] = [
                'id'               => $line->id,
                'entry_number'     => $line->journalEntry->entry_number ?? null,
                'entry_date'       => $line->journalEntry->entry_date ? $line->journalEntry->entry_date->format('Y-m-d') : null,
                'account_name'     => $counterpartAccountName,
                'line_notes'       => $line->line_notes ?? $line->journalEntry->notes ?? null,
                'cost_center_id'   => $line->cost_center_id,
                'cost_center_name' => $line->costCenter?->name,
                'debit'            => $debit,
                'credit'           => $credit,
                'running_total'    => round($runningBalance, 2),
                'source_type'      => $sourceType,
                'source_id'        => $sourceId,
            ];
        }

        $summaryData = [
            'sub_ledger_type'     => strtolower(class_basename($type)),
            'sub_ledger_id'       => (int) $id,
            'opening_balance'     => round($openingBalance, 2),
            'total_period_debit'  => round($totalPeriodDebit, 2),
            'total_period_credit' => round($totalPeriodCredit, 2),
            'closing_balance'     => round($runningBalance, 2),
        ];

        return response()->json([
            'success'      => true,
            'data'         => $reportLines,
            'grandSummary' => $summaryData,
            'meta'         => $summaryData,
        ]);
    }

    /**
     * 2ب. ملخص أرصدة الأستاذ المساعد ومطابقته مع الحساب الحاكم في الأستاذ العام
     */
    public function subLedgerSummary(Request $request): JsonResponse
    {
        $request->validate([
            'sub_ledger_type' => ['required', 'string'],
            'only_non_zero'   => ['nullable', 'boolean'],
            'search'          => ['nullable', 'string', 'max:150'],
        ]);

        $fiscalYear = $this->resolveOptionalFiscalYear($request);
        $fiscalYearId = $fiscalYear?->id;
        $costCenterIds = $this->resolveOptionalCostCenterIds($request);

        $type = $this->normalizeSubLedgerType((string) $request->sub_ledger_type);
        $controlCode = $this->resolveControlAccountCodeForSubLedger($type);

        if ($controlCode === null) {
            return response()->json([
                'success' => false,
                'message' => 'نوع الحساب المساعد المحدد غير مدعوم.',
            ], 422);
        }

        $fromDate = $request->from_date ? Carbon::parse($request->from_date)->startOfDay() : null;
        $toDate = $request->to_date ? Carbon::parse($request->to_date)->endOfDay() : null;
        $openingCutoff = $this->resolveOpeningCutoffDate($fromDate, $fiscalYear);
        $periodEnd = $toDate ?? ($fiscalYear?->end_date ? $fiscalYear->end_date->copy()->endOfDay() : null);
        $isDebitNature = $this->isSubLedgerDebitNature($type);
        $onlyNonZero = filter_var($request->input('only_non_zero', false), FILTER_VALIDATE_BOOLEAN);
        $search = $request->filled('search') ? mb_strtolower(trim((string) $request->input('search'))) : null;

        $isBranchPhysicalEntity = in_array($type, [Treasury::class, Bank::class, Store::class], true);
        $scopedEntityId = $this->resolveScopedSubLedgerEntityId($request, $type);
        $effectiveCostCenterIds = $isBranchPhysicalEntity ? null : $costCenterIds;

        $openingById = [];
        $openingQuery = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->whereNull('journal_entries.deleted_at')
            ->where('journal_entry_lines.sub_ledger_type', $type)
            ->whereNotNull('journal_entry_lines.sub_ledger_id')
            ->when($scopedEntityId, fn ($q) => $q->where('journal_entry_lines.sub_ledger_id', $scopedEntityId))
            ->when($effectiveCostCenterIds, fn ($q) => $this->applyCostCenterEntryScope($q, $effectiveCostCenterIds));

        $this->applyOpeningEntryScope($openingQuery, $openingCutoff, $periodEnd, $fiscalYearId);

        $openingRows = $openingQuery
            ->groupBy('journal_entry_lines.sub_ledger_id')
            ->selectRaw('journal_entry_lines.sub_ledger_id as entity_id, COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
            ->get();

        foreach ($openingRows as $row) {
            $openingById[(int) $row->entity_id] = [
                'debit'  => (float) $row->total_debit,
                'credit' => (float) $row->total_credit,
            ];
        }

        $periodRows = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->whereNull('journal_entries.deleted_at')
            ->where('journal_entries.type', '!=', JournalEntry::TYPE_OPENING_BALANCE)
            ->where('journal_entry_lines.sub_ledger_type', $type)
            ->whereNotNull('journal_entry_lines.sub_ledger_id')
            ->when($scopedEntityId, fn ($q) => $q->where('journal_entry_lines.sub_ledger_id', $scopedEntityId))
            ->when($fiscalYearId, fn ($q) => $q->where('journal_entries.fiscal_year_id', $fiscalYearId))
            ->when($fromDate, fn ($q) => $q->whereDate('journal_entries.entry_date', '>=', $fromDate->toDateString()))
            ->when($toDate, fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $toDate->toDateString()))
            ->when($effectiveCostCenterIds, fn ($q) => $this->applyCostCenterEntryScope($q, $effectiveCostCenterIds))
            ->groupBy('journal_entry_lines.sub_ledger_id')
            ->selectRaw('journal_entry_lines.sub_ledger_id as entity_id, COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
            ->get();

        $periodById = [];
        foreach ($periodRows as $row) {
            $periodById[(int) $row->entity_id] = [
                'debit'  => (float) $row->total_debit,
                'credit' => (float) $row->total_credit,
            ];
        }

        $movementIds = array_values(array_unique(array_merge(array_keys($openingById), array_keys($periodById))));
        $entities = $type::query()
            ->withTrashed()
            ->when($scopedEntityId, fn ($q) => $q->where('id', $scopedEntityId))
            ->where(function ($q) use ($movementIds) {
                $q->whereNull('deleted_at');
                if (!empty($movementIds)) {
                    $q->orWhereIn('id', $movementIds);
                }
            })
            ->get();

        $items = [];
        $totalOpeningBalance = 0.00;
        $totalPeriodDebit = 0.00;
        $totalPeriodCredit = 0.00;
        $totalClosingBalance = 0.00;

        foreach ($entities as $entity) {
            $entityName = (string) ($entity->name ?? $entity->full_name ?? $entity->username ?? ('#' . $entity->id));
            $opDebit = $openingById[$entity->id]['debit'] ?? 0.00;
            $opCredit = $openingById[$entity->id]['credit'] ?? 0.00;
            $perDebit = $periodById[$entity->id]['debit'] ?? 0.00;
            $perCredit = $periodById[$entity->id]['credit'] ?? 0.00;

            $openingBalance = $isDebitNature ? ($opDebit - $opCredit) : ($opCredit - $opDebit);
            $closingBalance = $openingBalance + ($isDebitNature ? ($perDebit - $perCredit) : ($perCredit - $perDebit));

            if ($entity->trashed() && round($closingBalance, 2) == 0.0 && round($perDebit, 2) == 0.0 && round($perCredit, 2) == 0.0) {
                continue;
            }

            if ($onlyNonZero && round($closingBalance, 2) == 0.0 && round($perDebit, 2) == 0.0 && round($perCredit, 2) == 0.0) {
                continue;
            }

            if ($search !== null && !str_contains(mb_strtolower($entityName), $search)) {
                continue;
            }

            $totalOpeningBalance += $openingBalance;
            $totalPeriodDebit += $perDebit;
            $totalPeriodCredit += $perCredit;
            $totalClosingBalance += $closingBalance;

            $items[] = [
                'sub_ledger_id'          => $entity->id,
                'name'                   => $entityName,
                'nature'                 => $isDebitNature ? 'مدين' : 'دائن',
                'opening_balance'        => round($openingBalance, 2),
                'period_debit'           => round($perDebit, 2),
                'period_credit'          => round($perCredit, 2),
                'closing_balance'        => round($closingBalance, 2),
                'stored_current_balance' => ($effectiveCostCenterIds !== null) ? null : round((float) ($entity->current_balance ?? 0), 2),
            ];
        }

        // مطابقة إجمالي الدفتر المساعد مع رصيد الحساب الحاكم في الأستاذ العام (عند عدم حصره بكيان واحد فقط)
        $allAccounts = Account::all()->keyBy('id');
        $controlAccount = $allAccounts->firstWhere('code', $controlCode);
        $controlBalance = null;

        if ($controlAccount && $scopedEntityId === null) {
            $controlIds = $this->collectDescendantAccountIds($controlAccount->id, $allAccounts);
            $controlCutoff = $toDate ?? ($fiscalYear?->end_date ? $fiscalYear->end_date->copy()->endOfDay() : null);

            $controlTotals = JournalEntryLine::query()
                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->whereNull('journal_entries.deleted_at')
                ->whereIn('journal_entry_lines.account_id', $controlIds)
                ->when($effectiveCostCenterIds, fn ($q) => $this->applyCostCenterEntryScope($q, $effectiveCostCenterIds))
                ->when($controlCutoff, fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $controlCutoff->toDateString()))
                ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
                ->first();

            $cDebit = (float) ($controlTotals->total_debit ?? 0);
            $cCredit = (float) ($controlTotals->total_credit ?? 0);
            $controlBalance = round($isDebitNature ? ($cDebit - $cCredit) : ($cCredit - $cDebit), 2);
        }

        $roundedClosing = round($totalClosingBalance, 2);
        $reconciliationDiff = $controlBalance !== null ? round($roundedClosing - $controlBalance, 2) : null;

        $summaryData = [
            'sub_ledger_type'         => strtolower(class_basename($type)),
            'control_account_code'    => $controlCode,
            'control_account_name'    => $controlAccount?->name,
            'nature'                  => $isDebitNature ? 'debit' : 'credit',
            'nature_lbl'              => $isDebitNature ? 'مدين' : 'دائن',
            'entities_count'          => count($items),
            'total_opening_balance'   => round($totalOpeningBalance, 2),
            'total_period_debit'      => round($totalPeriodDebit, 2),
            'total_period_credit'     => round($totalPeriodCredit, 2),
            'total_closing_balance'   => $roundedClosing,
            'control_account_balance' => $controlBalance,
            'reconciliation_diff'     => $reconciliationDiff,
            'is_reconciled'           => $reconciliationDiff !== null && $reconciliationDiff == 0.0,
        ];

        return response()->json([
            'success'      => true,
            'data'         => $items,
            'grandSummary' => $summaryData,
            'meta'         => $summaryData,
        ]);
    }

    /**
     * 3. ميزان المراجعة بالأرصدة والمجاميع (Trial Balance)
     */
    public function trialBalance(Request $request): JsonResponse
    {
        $fiscalYear = $this->resolveOptionalFiscalYear($request);
        $fiscalYearId = $fiscalYear?->id;
        $costCenterIds = $this->resolveOptionalCostCenterIds($request);

        $fromDate = $request->from_date ? Carbon::parse($request->from_date)->startOfDay() : null;
        $toDate = $request->to_date ? Carbon::parse($request->to_date)->endOfDay() : null;
        $excludeClosing = $request->boolean('exclude_closing', false);
        $openingCutoff = $this->resolveOpeningCutoffDate($fromDate, $fiscalYear);
        $periodEnd = $toDate ?? ($fiscalYear?->end_date ? $fiscalYear->end_date->copy()->endOfDay() : null);

        $accounts = Account::orderBy('code', 'asc')->get();
        $accountsById = $accounts->keyBy('id');
        $parentIdsSet = $accounts->pluck('parent_id')->filter()->flip()->all();

        $openingMap = [];
        $openingQuery = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->whereNull('journal_entries.deleted_at')
            ->when($costCenterIds, fn ($q) => $q->whereIn('journal_entry_lines.cost_center_id', $costCenterIds));

        $this->applyOpeningEntryScope($openingQuery, $openingCutoff, $periodEnd, $fiscalYearId);

        $openingRows = $openingQuery
            ->groupBy('journal_entry_lines.account_id')
            ->selectRaw('journal_entry_lines.account_id, COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
            ->get();

        foreach ($openingRows as $row) {
            $openingMap[(int) $row->account_id] = [
                'debit'  => (float) $row->total_debit,
                'credit' => (float) $row->total_credit,
            ];
        }

        $periodRows = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->whereNull('journal_entries.deleted_at')
            ->where('journal_entries.type', '!=', JournalEntry::TYPE_OPENING_BALANCE)
            ->when($excludeClosing, fn ($q) => $q->where('journal_entries.type', '!=', JournalEntry::TYPE_CLOSING))
            ->when($fiscalYearId, fn ($q) => $q->where('journal_entries.fiscal_year_id', $fiscalYearId))
            ->when($fromDate, fn ($q) => $q->whereDate('journal_entries.entry_date', '>=', $fromDate->toDateString()))
            ->when($toDate, fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $toDate->toDateString()))
            ->when($costCenterIds, fn ($q) => $q->whereIn('journal_entry_lines.cost_center_id', $costCenterIds))
            ->groupBy('journal_entry_lines.account_id')
            ->selectRaw('journal_entry_lines.account_id, COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
            ->get();

        $periodMap = [];
        foreach ($periodRows as $row) {
            $periodMap[(int) $row->account_id] = [
                'debit'  => (float) $row->total_debit,
                'credit' => (float) $row->total_credit,
            ];
        }

        // تجميع الأرقام الخام لكل حساب وتصعيدها إلى الحسابات الأب (مجاميع الأرصدة)
        $rawAccumulated = [];
        foreach ($accounts as $account) {
            $rawAccumulated[$account->id] = [
                'op_debit'      => 0.00,
                'op_credit'     => 0.00,
                'period_debit'  => 0.00,
                'period_credit' => 0.00,
            ];
        }

        foreach ($accounts as $account) {
            $opD = $openingMap[$account->id]['debit'] ?? 0.00;
            $opC = $openingMap[$account->id]['credit'] ?? 0.00;
            $perD = $periodMap[$account->id]['debit'] ?? 0.00;
            $perC = $periodMap[$account->id]['credit'] ?? 0.00;

            if ($opD == 0.0 && $opC == 0.0 && $perD == 0.0 && $perC == 0.0) {
                continue;
            }

            $cursorId = $account->id;
            while ($cursorId && isset($rawAccumulated[$cursorId])) {
                $rawAccumulated[$cursorId]['op_debit'] += $opD;
                $rawAccumulated[$cursorId]['op_credit'] += $opC;
                $rawAccumulated[$cursorId]['period_debit'] += $perD;
                $rawAccumulated[$cursorId]['period_credit'] += $perC;

                $cursorId = $accountsById->get($cursorId)?->parent_id;
            }
        }

        $trialBalanceData = [];
        $grandOpeningDebit = 0.00;
        $grandOpeningCredit = 0.00;
        $grandTotalDebitPeriod = 0.00;
        $grandTotalCreditPeriod = 0.00;
        $grandClosingDebit = 0.00;
        $grandClosingCredit = 0.00;

        foreach ($accounts as $account) {
            $isDebitNature = $this->isAccountDebitNature($account);
            $hasChildren = isset($parentIdsSet[$account->id]);

            $opDebit = $rawAccumulated[$account->id]['op_debit'];
            $opCredit = $rawAccumulated[$account->id]['op_credit'];
            $periodDebit = $rawAccumulated[$account->id]['period_debit'];
            $periodCredit = $rawAccumulated[$account->id]['period_credit'];

            $openingBal = $isDebitNature ? ($opDebit - $opCredit) : ($opCredit - $opDebit);
            $closingBal = $openingBal + ($isDebitNature ? ($periodDebit - $periodCredit) : ($periodCredit - $periodDebit));

            $signedOpening = $opDebit - $opCredit;
            $openingDebitCol = $signedOpening > 0 ? round($signedOpening, 2) : 0.00;
            $openingCreditCol = $signedOpening < 0 ? round(abs($signedOpening), 2) : 0.00;

            $signedClosing = ($opDebit + $periodDebit) - ($opCredit + $periodCredit);
            $closingDebitCol = $signedClosing > 0 ? round($signedClosing, 2) : 0.00;
            $closingCreditCol = $signedClosing < 0 ? round(abs($signedClosing), 2) : 0.00;

            if (!$hasChildren) {
                $grandOpeningDebit += $openingDebitCol;
                $grandOpeningCredit += $openingCreditCol;
                $grandTotalDebitPeriod += $periodDebit;
                $grandTotalCreditPeriod += $periodCredit;
                $grandClosingDebit += $closingDebitCol;
                $grandClosingCredit += $closingCreditCol;
            }

            $trialBalanceData[] = [
                'id'              => $account->id,
                'code'            => $account->code,
                'name'            => $account->name,
                'parent_id'       => $account->parent_id,
                'is_parent'       => $hasChildren,
                'nature'          => $isDebitNature ? 'مدين' : 'دائن',
                'opening_balance' => round($openingBal, 2),
                'opening_debit'   => $openingDebitCol,
                'opening_credit'  => $openingCreditCol,
                'period_debit'    => round($periodDebit, 2),
                'period_credit'   => round($periodCredit, 2),
                'closing_balance' => round($closingBal, 2),
                'closing_debit'   => $closingDebitCol,
                'closing_credit'  => $closingCreditCol,
            ];
        }

        $roundedOpeningDebit = round($grandOpeningDebit, 2);
        $roundedOpeningCredit = round($grandOpeningCredit, 2);
        $roundedPeriodDebit = round($grandTotalDebitPeriod, 2);
        $roundedPeriodCredit = round($grandTotalCreditPeriod, 2);
        $roundedClosingDebit = round($grandClosingDebit, 2);
        $roundedClosingCredit = round($grandClosingCredit, 2);

        $totalsData = [
            'total_opening_debit'  => $roundedOpeningDebit,
            'total_opening_credit' => $roundedOpeningCredit,
            'total_period_debit'   => $roundedPeriodDebit,
            'total_period_credit'  => $roundedPeriodCredit,
            'total_closing_debit'  => $roundedClosingDebit,
            'total_closing_credit' => $roundedClosingCredit,
            'is_balanced'          => $roundedPeriodDebit === $roundedPeriodCredit,
            'is_balances_balanced' => $roundedClosingDebit === $roundedClosingCredit,
        ];

        return response()->json([
            'success'      => true,
            'data'         => $trialBalanceData,
            'grandSummary' => $totalsData,
            'totals'       => $totalsData,
        ]);
    }

    /**
     * 4. قائمة الدخل المالي متعددة المراحل (Income Statement)
     */
    public function incomeStatement(Request $request): JsonResponse
    {
        $fiscalYear = $this->resolveOptionalFiscalYear($request);
        $fiscalYearId = $fiscalYear?->id;
        $costCenterIds = $this->resolveOptionalCostCenterIds($request);

        $fromDate = $request->from_date ? Carbon::parse($request->from_date)->startOfDay() : null;
        $toDate = $request->to_date ? Carbon::parse($request->to_date)->endOfDay() : null;

        $pnlData = $this->computeIncomeStatementData($fiscalYear, $fiscalYearId, $fromDate, $toDate, $costCenterIds);

        $summaryData = [
            'from_date'          => $pnlData['from_date'],
            'to_date'            => $pnlData['to_date'],
            'operating_revenues' => $pnlData['totals']['operating_revenues'],
            'cost_of_goods_sold' => $pnlData['totals']['cost_of_goods_sold'],
            'gross_profit'       => $pnlData['totals']['gross_profit'],
            'operating_expenses' => $pnlData['totals']['operating_expenses'],
            'operating_profit'   => $pnlData['totals']['operating_profit'],
            'other_revenues'     => $pnlData['totals']['other_revenues'],
            'total_revenues'     => $pnlData['totals']['total_revenues'],
            'total_expenses'     => $pnlData['totals']['total_expenses'],
            'net_profit'         => $pnlData['totals']['net_profit'],
            'outcome_type'       => $pnlData['outcome_type'],
            'outcome_lbl'        => $pnlData['outcome_lbl'],
        ];

        return response()->json([
            'success'        => true,
            'data'           => [
                'revenues' => $pnlData['revenues'],
                'expenses' => $pnlData['expenses'],
            ],
            'sections'       => $pnlData['sections'],
            'grandSummary'   => $summaryData,
            // الحفاظ على المفاتيح المسطحة للتوافق العكسي
            'meta'           => [
                'from' => $summaryData['from_date'],
                'to'   => $summaryData['to_date'],
            ],
            'revenues'       => $pnlData['revenues'],
            'total_revenues' => $summaryData['total_revenues'],
            'expenses'       => $pnlData['expenses'],
            'total_expenses' => $summaryData['total_expenses'],
            'net_profit'     => $summaryData['net_profit'],
            'outcome_type'   => $pnlData['outcome_type'],
            'outcome_lbl'    => $pnlData['outcome_lbl'],
        ]);
    }

    /**
     * 4ب. حساب الأرباح والخسائر (Profit & Loss Account)
     */
    public function profitAndLoss(Request $request): JsonResponse
    {
        $fiscalYear = $this->resolveOptionalFiscalYear($request);
        $fiscalYearId = $fiscalYear?->id;
        $costCenterIds = $this->resolveOptionalCostCenterIds($request);

        $fromDate = $request->from_date ? Carbon::parse($request->from_date)->startOfDay() : null;
        $toDate = $request->to_date ? Carbon::parse($request->to_date)->endOfDay() : null;

        $pnlData = $this->computeIncomeStatementData($fiscalYear, $fiscalYearId, $fromDate, $toDate, $costCenterIds);
        $retainedAccount = Account::where('code', Account::CODE_RETAINED_EARNINGS)->first();

        $summaryData = [
            'from_date'                      => $pnlData['from_date'],
            'to_date'                        => $pnlData['to_date'],
            'total_debit'                    => $pnlData['totals']['total_expenses'],
            'total_credit'                   => $pnlData['totals']['total_revenues'],
            'net_profit'                     => $pnlData['totals']['net_profit'],
            'outcome_type'                   => $pnlData['outcome_type'],
            'outcome_lbl'                    => $pnlData['outcome_lbl'],
            'retained_earnings_account_code' => Account::CODE_RETAINED_EARNINGS,
            'retained_earnings_account_name' => $retainedAccount?->name ?? 'الأرباح والخسائر المرحلة',
            'is_closed_in_fiscal_year'       => $fiscalYear ? ($fiscalYear->closing_journal_entry_id !== null) : false,
        ];

        return response()->json([
            'success'      => true,
            'data'         => [
                'debit_side'  => $pnlData['expenses'],
                'credit_side' => $pnlData['revenues'],
            ],
            'grandSummary' => $summaryData,
            'meta'         => [
                'from' => $pnlData['from_date'],
                'to'   => $pnlData['to_date'],
            ],
        ]);
    }

    /**
     * 5. قائمة المركز المالي / الميزانية العمومية المصنفة (Balance Sheet)
     */
    public function balanceSheet(Request $request): JsonResponse
    {
        $fiscalYear = $this->resolveOptionalFiscalYear($request);
        $toDate = $request->to_date
            ? Carbon::parse($request->to_date)->endOfDay()
            : ($fiscalYear ? Carbon::parse($fiscalYear->end_date)->endOfDay() : null);

        $accounts = Account::orderBy('code', 'asc')->get();
        $parentIdsSet = $accounts->pluck('parent_id')->filter()->flip()->all();

        $periodRows = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->whereNull('journal_entries.deleted_at')
            ->when($toDate, fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $toDate->toDateString()))
            ->groupBy('journal_entry_lines.account_id')
            ->selectRaw('journal_entry_lines.account_id, COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
            ->get()
            ->keyBy('account_id');

        $assets = [];
        $currentAssets = [];
        $fixedAssets = [];
        $liabilitiesAndEquity = [];
        $currentLiabilities = [];
        $equity = [];

        $totalAssets = 0.00;
        $totalCurrentAssets = 0.00;
        $totalFixedAssets = 0.00;
        $totalLiabilitiesAndEquity = 0.00;
        $totalCurrentLiabilities = 0.00;
        $totalEquityAccounts = 0.00;

        $totalRevenues = 0.00;
        $totalExpenses = 0.00;

        foreach ($accounts as $account) {
            if (isset($parentIdsSet[$account->id])) {
                continue;
            }

            $code = (string) $account->code;
            $firstDigit = substr($code, 0, 1);
            $prefixTwo = substr($code, 0, 2);

            $row = $periodRows->get($account->id);
            $debit = (float) ($row->total_debit ?? 0);
            $credit = (float) ($row->total_credit ?? 0);

            // حساب الإيرادات والمصروفات التراكمية لتحديد صافي أرباح الفترة غير المقفلة
            if ($firstDigit === '3') $totalRevenues += ($credit - $debit);
            if ($firstDigit === '4') $totalExpenses += ($debit - $credit);

            // 1: الأصول (الأصول العادية مدين - دائن، والحسابات العكسية كالإهلاك تقلل الأصول)
            if ($firstDigit === '1') {
                $balance = $debit - $credit;
                if ($balance != 0) {
                    $item = [
                        'code'    => $account->code,
                        'name'    => $account->name,
                        'balance' => round($balance, 2),
                    ];
                    $totalAssets += $balance;
                    $assets[] = $item;

                    if ($prefixTwo === '11') {
                        $totalCurrentAssets += $balance;
                        $currentAssets[] = $item;
                    } else {
                        $totalFixedAssets += $balance;
                        $fixedAssets[] = $item;
                    }
                }
            }

            // 2: الالتزامات وحقوق الملكية (دائن - مدين)
            if ($firstDigit === '2') {
                $balance = $credit - $debit;
                if ($balance != 0) {
                    $item = [
                        'code'    => $account->code,
                        'name'    => $account->name,
                        'balance' => round($balance, 2),
                    ];
                    $totalLiabilitiesAndEquity += $balance;
                    $liabilitiesAndEquity[] = $item;

                    if ($prefixTwo === '21') {
                        $totalCurrentLiabilities += $balance;
                        $currentLiabilities[] = $item;
                    } else {
                        $totalEquityAccounts += $balance;
                        $equity[] = $item;
                    }
                }
            }
        }

        $currentPeriodNetProfit = $totalRevenues - $totalExpenses;
        $totalLiabilitiesAndEquity += $currentPeriodNetProfit;
        $totalEquityWithProfit = $totalEquityAccounts + $currentPeriodNetProfit;

        $isBalanced = round($totalAssets, 2) === round($totalLiabilitiesAndEquity, 2);
        $asOfDate = $toDate ? $toDate->format('Y-m-d') : now()->format('Y-m-d');

        $summaryData = [
            'as_of_date'                   => $asOfDate,
            'total_current_assets'         => round($totalCurrentAssets, 2),
            'total_fixed_assets'           => round($totalFixedAssets, 2),
            'total_assets'                 => round($totalAssets, 2),
            'total_current_liabilities'    => round($totalCurrentLiabilities, 2),
            'total_equity'                 => round($totalEquityWithProfit, 2),
            'current_period_net_profit'    => round($currentPeriodNetProfit, 2),
            'total_liabilities_and_equity' => round($totalLiabilitiesAndEquity, 2),
            'is_perfectly_balanced'        => $isBalanced,
        ];

        return response()->json([
            'success'                => true,
            'data'                   => [
                'assets'                 => $assets,
                'liabilities_and_equity' => $liabilitiesAndEquity,
            ],
            'sections'               => [
                'current_assets'      => [
                    'items' => $currentAssets,
                    'total' => round($totalCurrentAssets, 2),
                ],
                'fixed_assets'        => [
                    'items' => $fixedAssets,
                    'total' => round($totalFixedAssets, 2),
                ],
                'current_liabilities' => [
                    'items' => $currentLiabilities,
                    'total' => round($totalCurrentLiabilities, 2),
                ],
                'equity'              => [
                    'items'                     => $equity,
                    'current_period_net_profit' => round($currentPeriodNetProfit, 2),
                    'total'                     => round($totalEquityWithProfit, 2),
                ],
            ],
            'grandSummary'           => $summaryData,
            // الحفاظ على البنية القديمة للتوافقية
            'as_of_date'             => $asOfDate,
            'assets'                 => [
                'items'        => $assets,
                'total_assets' => round($totalAssets, 2),
            ],
            'liabilities_and_equity' => [
                'items'                        => $liabilitiesAndEquity,
                'current_period_net_profit'    => round($currentPeriodNetProfit, 2),
                'total_liabilities_and_equity' => round($totalLiabilitiesAndEquity, 2),
            ],
            'is_perfectly_balanced'  => $isBalanced,
        ]);
    }

    /**
     * 6. قائمة التدفقات النقدية بالطريقة المباشرة (Cash Flow Statement)
     */
    public function cashFlow(Request $request): JsonResponse
    {
        $fiscalYear = $this->resolveOptionalFiscalYear($request);
        $fiscalYearId = $fiscalYear?->id;

        $fromDate = $request->from_date ? Carbon::parse($request->from_date)->startOfDay() : null;
        $toDate = $request->to_date ? Carbon::parse($request->to_date)->endOfDay() : null;
        $openingCutoff = $this->resolveOpeningCutoffDate($fromDate, $fiscalYear);

        $accounts = Account::all();
        $parentIdsSet = $accounts->pluck('parent_id')->filter()->flip()->all();

        $cashAccounts = $accounts->filter(function (Account $account) use ($parentIdsSet) {
            if (isset($parentIdsSet[$account->id])) {
                return false;
            }
            $code = (string) $account->code;
            return str_starts_with($code, Account::CODE_TREASURY)
                || str_starts_with($code, Account::CODE_BANKS)
                || in_array($account->type, ['cash', 'bank'], true);
        });

        $cashAccountIds = $cashAccounts->pluck('id')->all();
        $cashAccountIdLookup = array_flip($cashAccountIds);

        $scopedTreasuryId = $request->user()?->scopedTreasuryId();
        $scopedBankId = $request->user()?->scopedBankId();
        $treasuryAccountIds = $cashAccounts
            ->filter(fn (Account $a) => str_starts_with((string) $a->code, Account::CODE_TREASURY) || $a->type === 'cash')
            ->pluck('id')
            ->all();
        $bankAccountIds = $cashAccounts
            ->filter(fn (Account $a) => str_starts_with((string) $a->code, Account::CODE_BANKS) || $a->type === 'bank')
            ->pluck('id')
            ->all();
        $treasuryAccountLookup = array_flip($treasuryAccountIds);
        $bankAccountLookup = array_flip($bankAccountIds);
        $hasCashEntityScope = $scopedTreasuryId !== null || $scopedBankId !== null;

        $applyCashScopeToQuery = function ($query) use ($hasCashEntityScope, $scopedTreasuryId, $scopedBankId, $treasuryAccountIds, $bankAccountIds) {
            if (!$hasCashEntityScope) {
                return;
            }
            $query->where(function ($outer) use ($scopedTreasuryId, $scopedBankId, $treasuryAccountIds, $bankAccountIds) {
                if (!empty($treasuryAccountIds)) {
                    $outer->orWhere(function ($tq) use ($scopedTreasuryId, $treasuryAccountIds) {
                        $tq->whereIn('journal_entry_lines.account_id', $treasuryAccountIds);
                        if ($scopedTreasuryId !== null) {
                            $tq->where('journal_entry_lines.sub_ledger_type', Treasury::class)
                               ->where('journal_entry_lines.sub_ledger_id', $scopedTreasuryId);
                        }
                    });
                }
                if (!empty($bankAccountIds)) {
                    $outer->orWhere(function ($bq) use ($scopedBankId, $bankAccountIds) {
                        $bq->whereIn('journal_entry_lines.account_id', $bankAccountIds);
                        if ($scopedBankId !== null) {
                            $bq->where('journal_entry_lines.sub_ledger_type', Bank::class)
                               ->where('journal_entry_lines.sub_ledger_id', $scopedBankId);
                        }
                    });
                }
            });
        };

        $lineMatchesCashScope = function (JournalEntryLine $line) use (
            $cashAccountIdLookup,
            $hasCashEntityScope,
            $scopedTreasuryId,
            $scopedBankId,
            $treasuryAccountLookup,
            $bankAccountLookup
        ): bool {
            if (!isset($cashAccountIdLookup[$line->account_id])) {
                return false;
            }
            if (!$hasCashEntityScope) {
                return true;
            }
            if (isset($treasuryAccountLookup[$line->account_id])) {
                if ($scopedTreasuryId === null) {
                    return true;
                }
                return $line->sub_ledger_type === Treasury::class && (int) $line->sub_ledger_id === $scopedTreasuryId;
            }
            if (isset($bankAccountLookup[$line->account_id])) {
                if ($scopedBankId === null) {
                    return true;
                }
                return $line->sub_ledger_type === Bank::class && (int) $line->sub_ledger_id === $scopedBankId;
            }
            return false;
        };

        $openingCashBalance = 0.00;
        if ($openingCutoff !== null && !empty($cashAccountIds)) {
            $openingQuery = JournalEntryLine::query()
                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->whereNull('journal_entries.deleted_at')
                ->whereIn('journal_entry_lines.account_id', $cashAccountIds)
                ->whereDate('journal_entries.entry_date', '<', $openingCutoff->toDateString());
            $applyCashScopeToQuery($openingQuery);
            $openingTotals = $openingQuery
                ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
                ->first();

            $openingCashBalance = (float) ($openingTotals->total_debit ?? 0) - (float) ($openingTotals->total_credit ?? 0);
        }

        $inflowBuckets = [];
        $outflowBuckets = [];
        $totalInflows = 0.00;
        $totalOutflows = 0.00;
        $activityTotals = [
            'operating' => 0.00,
            'investing' => 0.00,
            'financing' => 0.00,
        ];

        if (!empty($cashAccountIds)) {
            $cashEntriesQuery = JournalEntryLine::query()
                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->whereNull('journal_entries.deleted_at')
                ->whereIn('journal_entry_lines.account_id', $cashAccountIds)
                ->when($fiscalYearId, fn ($q) => $q->where('journal_entries.fiscal_year_id', $fiscalYearId))
                ->when($fromDate, fn ($q) => $q->whereDate('journal_entries.entry_date', '>=', $fromDate->toDateString()))
                ->when($toDate, fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $toDate->toDateString()));
            $applyCashScopeToQuery($cashEntriesQuery);
            $cashEntryIds = $cashEntriesQuery
                ->distinct()
                ->pluck('journal_entries.id');

            if ($cashEntryIds->isNotEmpty()) {
                $entries = JournalEntry::with(['lines.account'])
                    ->whereIn('id', $cashEntryIds)
                    ->get();

                foreach ($entries as $entry) {
                    $entryCashNet = 0.00;
                    foreach ($entry->lines as $line) {
                        if ($lineMatchesCashScope($line)) {
                            $entryCashNet += ((float) $line->debit - (float) $line->credit);
                        }
                    }

                    if (round($entryCashNet, 2) == 0.0) {
                        continue; // تحويل داخلي بين الخزائن والبنوك لا يغير صافي النقدية
                    }

                    $isInflow = $entryCashNet > 0;
                    $amount = abs($entryCashNet);

                    $counterpartCode = $this->resolveCashFlowCounterpartCode($entry, $cashAccountIdLookup, $isInflow);
                    $classified = $this->classifyCashFlowCounterpart($counterpartCode, $isInflow);

                    $activityTotals[$classified['activity']] += $isInflow ? $amount : -$amount;

                    if ($isInflow) {
                        $totalInflows += $amount;
                        if (!isset($inflowBuckets[$classified['key']])) {
                            $inflowBuckets[$classified['key']] = [
                                'key'      => $classified['key'],
                                'label'    => $classified['label'],
                                'activity' => $classified['activity'],
                                'amount'   => 0.00,
                            ];
                        }
                        $inflowBuckets[$classified['key']]['amount'] += $amount;
                    } else {
                        $totalOutflows += $amount;
                        if (!isset($outflowBuckets[$classified['key']])) {
                            $outflowBuckets[$classified['key']] = [
                                'key'      => $classified['key'],
                                'label'    => $classified['label'],
                                'activity' => $classified['activity'],
                                'amount'   => 0.00,
                            ];
                        }
                        $outflowBuckets[$classified['key']]['amount'] += $amount;
                    }
                }
            }
        }

        $inflows = array_values(array_map(function (array $row) {
            $row['amount'] = round($row['amount'], 2);
            return $row;
        }, $inflowBuckets));

        $outflows = array_values(array_map(function (array $row) {
            $row['amount'] = round($row['amount'], 2);
            return $row;
        }, $outflowBuckets));

        $netCashFlow = $totalInflows - $totalOutflows;
        $closingCashBalance = $openingCashBalance + $netCashFlow;

        $summaryData = [
            'from_date'            => $fromDate ? $fromDate->format('Y-m-d') : ($fiscalYear ? $fiscalYear->start_date->format('Y-m-d') : 'تأسيس المنظومة'),
            'to_date'              => $toDate ? $toDate->format('Y-m-d') : ($fiscalYear ? $fiscalYear->end_date->format('Y-m-d') : now()->format('Y-m-d')),
            'opening_cash_balance' => round($openingCashBalance, 2),
            'total_inflows'        => round($totalInflows, 2),
            'total_outflows'       => round($totalOutflows, 2),
            'net_cash_flow'        => round($netCashFlow, 2),
            'closing_cash_balance' => round($closingCashBalance, 2),
            'operating_cash_flow'  => round($activityTotals['operating'], 2),
            'investing_cash_flow'  => round($activityTotals['investing'], 2),
            'financing_cash_flow'  => round($activityTotals['financing'], 2),
        ];

        return response()->json([
            'success'      => true,
            'data'         => [
                'inflows'  => $inflows,
                'outflows' => $outflows,
            ],
            'grandSummary' => $summaryData,
            'meta'         => [
                'from' => $summaryData['from_date'],
                'to'   => $summaryData['to_date'],
            ],
        ]);
    }

    /**
     * احتساب بيانات قائمة الدخل وحساب الأرباح والخسائر مع استثناء قيود الإقفال السنوية
     *
     * @param array<int, int>|null $costCenterIds
     * @return array<string, mixed>
     */
    private function computeIncomeStatementData(
        ?FiscalYear $fiscalYear,
        ?int $fiscalYearId,
        ?Carbon $fromDate,
        ?Carbon $toDate,
        ?array $costCenterIds
    ): array {
        $accounts = Account::orderBy('code', 'asc')->get();
        $parentIdsSet = $accounts->pluck('parent_id')->filter()->flip()->all();

        $periodRows = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->whereNull('journal_entries.deleted_at')
            ->where('journal_entries.type', '!=', JournalEntry::TYPE_CLOSING)
            ->when($fiscalYearId, fn ($q) => $q->where('journal_entries.fiscal_year_id', $fiscalYearId))
            ->when($fromDate, fn ($q) => $q->whereDate('journal_entries.entry_date', '>=', $fromDate->toDateString()))
            ->when($toDate, fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $toDate->toDateString()))
            ->when($costCenterIds, fn ($q) => $q->whereIn('journal_entry_lines.cost_center_id', $costCenterIds))
            ->groupBy('journal_entry_lines.account_id')
            ->selectRaw('journal_entry_lines.account_id, COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
            ->get()
            ->keyBy('account_id');

        $revenues = [];
        $expenses = [];
        $operatingRevenuesList = [];
        $otherRevenuesList = [];
        $cogsList = [];
        $operatingExpensesList = [];

        $totalOperatingRevenues = 0.00;
        $totalOtherRevenues = 0.00;
        $totalCogs = 0.00;
        $totalOperatingExpenses = 0.00;

        foreach ($accounts as $account) {
            if (isset($parentIdsSet[$account->id])) {
                continue;
            }

            $code = (string) $account->code;
            $firstDigit = substr($code, 0, 1);
            $prefixTwo = substr($code, 0, 2);

            $row = $periodRows->get($account->id);
            $debit = (float) ($row->total_debit ?? 0);
            $credit = (float) ($row->total_credit ?? 0);

            if ($firstDigit === '3') {
                $netRevenue = $credit - $debit;
                if ($netRevenue != 0) {
                    $item = [
                        'code'    => $account->code,
                        'name'    => $account->name,
                        'balance' => round($netRevenue, 2),
                    ];
                    $revenues[] = $item;

                    if ($prefixTwo === '31') {
                        $totalOperatingRevenues += $netRevenue;
                        $operatingRevenuesList[] = $item;
                    } else {
                        $totalOtherRevenues += $netRevenue;
                        $otherRevenuesList[] = $item;
                    }
                }
            }

            if ($firstDigit === '4') {
                $netExpense = $debit - $credit;
                if ($netExpense != 0) {
                    $item = [
                        'code'    => $account->code,
                        'name'    => $account->name,
                        'balance' => round($netExpense, 2),
                    ];
                    $expenses[] = $item;

                    if ($prefixTwo === '42') {
                        $totalCogs += $netExpense;
                        $cogsList[] = $item;
                    } else {
                        $totalOperatingExpenses += $netExpense;
                        $operatingExpensesList[] = $item;
                    }
                }
            }
        }

        $totalRevenues = $totalOperatingRevenues + $totalOtherRevenues;
        $totalExpenses = $totalCogs + $totalOperatingExpenses;
        $grossProfit = $totalOperatingRevenues - $totalCogs;
        $operatingProfit = $grossProfit - $totalOperatingExpenses;
        $netProfit = $totalRevenues - $totalExpenses;

        $outcomeType = $netProfit >= 0 ? 'profit' : 'loss';
        $outcomeLbl = $netProfit >= 0 ? 'صافي أرباح النشاط' : 'صافي خسائر النشاط';

        return [
            'from_date'    => $fromDate ? $fromDate->format('Y-m-d') : ($fiscalYear ? $fiscalYear->start_date->format('Y-m-d') : 'تأسيس المنظومة'),
            'to_date'      => $toDate ? $toDate->format('Y-m-d') : ($fiscalYear ? $fiscalYear->end_date->format('Y-m-d') : now()->format('Y-m-d')),
            'revenues'     => $revenues,
            'expenses'     => $expenses,
            'outcome_type' => $outcomeType,
            'outcome_lbl'  => $outcomeLbl,
            'sections'     => [
                'operating_revenues' => [
                    'items' => $operatingRevenuesList,
                    'total' => round($totalOperatingRevenues, 2),
                ],
                'cost_of_goods_sold' => [
                    'items' => $cogsList,
                    'total' => round($totalCogs, 2),
                ],
                'gross_profit'       => round($grossProfit, 2),
                'operating_expenses' => [
                    'items' => $operatingExpensesList,
                    'total' => round($totalOperatingExpenses, 2),
                ],
                'operating_profit'   => round($operatingProfit, 2),
                'other_revenues'     => [
                    'items' => $otherRevenuesList,
                    'total' => round($totalOtherRevenues, 2),
                ],
                'net_profit'         => round($netProfit, 2),
            ],
            'totals'       => [
                'operating_revenues' => round($totalOperatingRevenues, 2),
                'cost_of_goods_sold' => round($totalCogs, 2),
                'gross_profit'       => round($grossProfit, 2),
                'operating_expenses' => round($totalOperatingExpenses, 2),
                'operating_profit'   => round($operatingProfit, 2),
                'other_revenues'     => round($totalOtherRevenues, 2),
                'total_revenues'     => round($totalRevenues, 2),
                'total_expenses'     => round($totalExpenses, 2),
                'net_profit'         => round($netProfit, 2),
            ],
        ];
    }

    /**
     * تضمين القيود السابقة للقطع الزمني بالإضافة إلى قيود الأرصدة الافتتاحية داخل النطاق ضمن عمود الرصيد الافتتاحي
     */
    private function applyOpeningEntryScope(
        $query,
        ?Carbon $openingCutoff,
        ?Carbon $periodEnd,
        ?int $fiscalYearId
    ): void {
        $query->where(function ($q) use ($openingCutoff, $periodEnd, $fiscalYearId) {
            $q->where(function ($opQ) use ($openingCutoff, $periodEnd, $fiscalYearId) {
                $opQ->where('journal_entries.type', JournalEntry::TYPE_OPENING_BALANCE)
                    ->when($fiscalYearId, fn ($sub) => $sub->where('journal_entries.fiscal_year_id', $fiscalYearId))
                    ->when($openingCutoff, fn ($sub) => $sub->whereDate('journal_entries.entry_date', '>=', $openingCutoff->toDateString()))
                    ->when($periodEnd, fn ($sub) => $sub->whereDate('journal_entries.entry_date', '<=', $periodEnd->toDateString()));
            });

            if ($openingCutoff !== null) {
                $q->orWhereDate('journal_entries.entry_date', '<', $openingCutoff->toDateString());
            }
        });
    }

    /**
     * تحديد تاريخ القطع لحساب الأرصدة الافتتاحية المرحلة قبل الفترة المختارة
     */
    private function resolveOpeningCutoffDate(?Carbon $fromDate, ?FiscalYear $fiscalYear): ?Carbon
    {
        if ($fromDate !== null) {
            return $fromDate;
        }

        if ($fiscalYear !== null && $fiscalYear->start_date) {
            return $fiscalYear->start_date->copy()->startOfDay();
        }

        return null;
    }

    /**
     * تحديد طبيعة الحساب من عمود nature المخزن مع تراجع آمن لبادئة الكود
     */
    private function isAccountDebitNature(Account $account): bool
    {
        if (in_array($account->nature, ['debit', 'credit'], true)) {
            return $account->nature === 'debit';
        }

        return in_array(substr((string) $account->code, 0, 1), ['1', '4'], true);
    }

    /**
     * جمع معرف الحساب وجميع الحسابات الفرعية التابعة له في الشجرة
     *
     * @param Collection<int, Account> $accountsById
     * @return array<int, int>
     */
    private function collectDescendantAccountIds(int $rootAccountId, Collection $accountsById): array
    {
        $childrenByParent = [];
        foreach ($accountsById as $account) {
            if ($account->parent_id !== null) {
                $childrenByParent[(int) $account->parent_id][] = (int) $account->id;
            }
        }

        $ids = [];
        $queue = [$rootAccountId];
        $visited = [];

        while (!empty($queue)) {
            $currentId = array_shift($queue);
            if (isset($visited[$currentId])) {
                continue;
            }
            $visited[$currentId] = true;
            $ids[] = $currentId;

            foreach ($childrenByParent[$currentId] ?? [] as $childId) {
                $queue[] = $childId;
            }
        }

        return $ids;
    }

    /**
     * توحيد اسم كلاس الدفتر المساعد من الصيغ المختصرة
     */
    private function normalizeSubLedgerType(string $type): string
    {
        $typeMap = [
            'customer'             => Customer::class,
            'client'               => Customer::class,
            'supplier'             => Supplier::class,
            'treasury'             => Treasury::class,
            'bank'                 => Bank::class,
            'expense'              => Expense::class,
            'employee'             => Employee::class,
            'user'                 => User::class,
            'designer'             => User::class,
            'store'                => Store::class,
            'sales_representative' => SalesRepresentative::class,
            'salesrepresentative'  => SalesRepresentative::class,
            'sales_rep'            => SalesRepresentative::class,
            'representative'       => SalesRepresentative::class,
        ];

        $normalized = strtolower(trim($type));

        return $typeMap[$normalized] ?? $type;
    }

    /**
     * تحديد طبيعة الرصيد للكيان المساعد (مدين أم دائن)
     */
    private function isSubLedgerDebitNature(string $subLedgerClass): bool
    {
        return in_array($subLedgerClass, [
            Customer::class,
            Bank::class,
            Treasury::class,
            Expense::class,
            Store::class,
        ], true);
    }

    /**
     * ربط كلاس الدفتر المساعد بكود الحساب الحاكم في شجرة الحسابات القياسية
     */
    private function resolveControlAccountCodeForSubLedger(string $subLedgerClass): ?string
    {
        return match ($subLedgerClass) {
            Customer::class            => Account::CODE_CUSTOMERS,
            Supplier::class            => Account::CODE_SUPPLIERS,
            Treasury::class            => Account::CODE_TREASURY,
            Bank::class                => Account::CODE_BANKS,
            Expense::class             => Account::CODE_EXPENSES,
            Employee::class            => Account::CODE_EMPLOYEE_PAYROLL,
            SalesRepresentative::class => Account::CODE_SALES_REPS_LEDGER,
            User::class                => Account::CODE_DESIGNERS_LEDGER,
            Store::class               => Account::CODE_INVENTORY,
            default                    => null,
        };
    }

    /**
     * تحديد كود الحساب المقابل الرئيسي في قيد النقدية لتصنيف التدفق النقدي
     *
     * @param array<int, int> $cashAccountIdLookup
     */
    private function resolveCashFlowCounterpartCode(
        JournalEntry $entry,
        array $cashAccountIdLookup,
        bool $isInflow
    ): ?string {
        $candidates = $entry->lines->filter(function (JournalEntryLine $line) use ($cashAccountIdLookup, $isInflow) {
            if (isset($cashAccountIdLookup[$line->account_id])) {
                return false;
            }
            $amount = $isInflow ? (float) $line->credit : (float) $line->debit;
            return $amount > 0;
        });

        if ($candidates->isEmpty()) {
            return null;
        }

        // استبعاد أسطر الجرد الآلي (المخزون / تكلفة البضاعة) عند وجود حساب تشغيلي أو إيراد مقابل واضح
        $operational = $candidates->filter(function (JournalEntryLine $line) {
            $code = (string) ($line->account?->code ?? '');
            return !in_array($code, [Account::CODE_INVENTORY, Account::CODE_COGS], true);
        });

        $pool = $operational->isNotEmpty() ? $operational : $candidates;

        $codeWeights = [];
        foreach ($pool as $line) {
            $code = (string) ($line->account?->code ?? '');
            if ($code === '') {
                continue;
            }
            $weight = $isInflow ? (float) $line->credit : (float) $line->debit;
            $codeWeights[$code] = ($codeWeights[$code] ?? 0.0) + $weight;
        }

        if (empty($codeWeights)) {
            return null;
        }

        arsort($codeWeights);

        return (string) array_key_first($codeWeights);
    }

    /**
     * تصنيف بند التدفق النقدي حسب كود الحساب المقابل في الشجرة القياسية
     *
     * @return array{key: string, label: string, activity: string}
     */
    private function classifyCashFlowCounterpart(?string $code, bool $isInflow): array
    {
        $code = (string) ($code ?? '');

        if ($isInflow) {
            return match (true) {
                str_starts_with($code, Account::CODE_CUSTOMERS) => [
                    'key'      => 'customer_collections',
                    'label'    => 'تحصيلات نقدية من العملاء',
                    'activity' => 'operating',
                ],
                str_starts_with($code, '31'), str_starts_with($code, '32') => [
                    'key'      => 'cash_sales_and_revenues',
                    'label'    => 'مبيعات وإيرادات نقدية',
                    'activity' => 'operating',
                ],
                str_starts_with($code, '22') => [
                    'key'      => 'capital_contributions',
                    'label'    => 'إيداعات رأس المال والتمويل',
                    'activity' => 'financing',
                ],
                str_starts_with($code, Account::CODE_EMPLOYEE_LOANS) => [
                    'key'      => 'employee_loan_repayments',
                    'label'    => 'استرداد سلف الموظفين',
                    'activity' => 'operating',
                ],
                str_starts_with($code, Account::CODE_SUPPLIERS) => [
                    'key'      => 'supplier_refunds',
                    'label'    => 'مبالغ مستردة من الموردين',
                    'activity' => 'operating',
                ],
                str_starts_with($code, '12') => [
                    'key'      => 'asset_disposals',
                    'label'    => 'متحصلات بيع أصول ثابتة',
                    'activity' => 'investing',
                ],
                default => [
                    'key'      => 'other_inflows',
                    'label'    => 'مقبوضات نقدية أخرى',
                    'activity' => 'operating',
                ],
            };
        }

        return match (true) {
            str_starts_with($code, Account::CODE_SUPPLIERS) => [
                'key'      => 'supplier_payments',
                'label'    => 'مدفوعات للموردين',
                'activity' => 'operating',
            ],
            str_starts_with($code, Account::CODE_INVENTORY), str_starts_with($code, '42') => [
                'key'      => 'cash_purchases',
                'label'    => 'مشتريات نقدية وتكاليف مخزون',
                'activity' => 'operating',
            ],
            str_starts_with($code, Account::CODE_EMPLOYEE_EXPENSES),
            str_starts_with($code, Account::CODE_EMPLOYEE_PAYROLL),
            str_starts_with($code, Account::CODE_EMPLOYEE_LOANS) => [
                'key'      => 'payroll_and_loans',
                'label'    => 'رواتب وأجور وسلف الموظفين',
                'activity' => 'operating',
            ],
            str_starts_with($code, Account::CODE_DESIGN_EXPENSES),
            str_starts_with($code, Account::CODE_DESIGNERS_LEDGER) => [
                'key'      => 'designer_commissions',
                'label'    => 'عمولات ومستحقات التصميم',
                'activity' => 'operating',
            ],
            str_starts_with($code, Account::CODE_SALES_REP_COMMISSIONS),
            str_starts_with($code, Account::CODE_SALES_REPS_LEDGER) => [
                'key'      => 'sales_rep_commissions',
                'label'    => 'عمولات ومستحقات مناديب المبيعات',
                'activity' => 'operating',
            ],
            str_starts_with($code, '41') => [
                'key'      => 'operating_expenses',
                'label'    => 'مصروفات تشغيلية وإدارية',
                'activity' => 'operating',
            ],
            str_starts_with($code, Account::CODE_CUSTOMERS) => [
                'key'      => 'customer_refunds',
                'label'    => 'مرتجعات ومبالغ مسددة للعملاء',
                'activity' => 'operating',
            ],
            str_starts_with($code, '12') => [
                'key'      => 'fixed_asset_purchases',
                'label'    => 'شراء أصول ثابتة ومعدات',
                'activity' => 'investing',
            ],
            str_starts_with($code, '22') => [
                'key'      => 'equity_drawings',
                'label'    => 'مسحوبات وتخفيضات حقوق الملكية',
                'activity' => 'financing',
            ],
            default => [
                'key'      => 'other_outflows',
                'label'    => 'مدفوعات نقدية أخرى',
                'activity' => 'operating',
            ],
        };
    }

    /**
     * التحقق من معامل السنة المالية الاختياري في التقارير دون فرضه على العملاء الحاليين
     */
    private function resolveOptionalFiscalYear(Request $request): ?FiscalYear
    {
        if (!$request->filled('fiscal_year_id')) {
            return null;
        }

        $validated = $request->validate([
            'fiscal_year_id' => [
                'integer',
                Rule::exists('fiscal_years', 'id')->whereNull('deleted_at'),
            ],
        ]);

        return FiscalYear::findOrFail($validated['fiscal_year_id']);
    }

    /**
     * التحقق من معامل مركز التكلفة الاختياري وتجميع معرفاته الشجرية (المركز وفروعه)
     * مع فرض مركز التكلفة المعيّن للمستخدم المقيّد لحماية العزل الأمني
     *
     * @return array<int, int>|null
     */
    private function resolveOptionalCostCenterIds(Request $request): ?array
    {
        $scopedCostCenterId = $request->user()?->scopedCostCenterId();
        if ($scopedCostCenterId !== null) {
            $costCenter = CostCenter::find($scopedCostCenterId);
            return $costCenter ? $costCenter->getSelfAndDescendantIds() : [$scopedCostCenterId];
        }

        if (!$request->filled('cost_center_id')) {
            return null;
        }

        $validated = $request->validate([
            'cost_center_id' => [
                'integer',
                Rule::exists('cost_centers', 'id')->whereNull('deleted_at'),
            ],
        ]);

        $costCenter = CostCenter::findOrFail($validated['cost_center_id']);

        return $costCenter->getSelfAndDescendantIds();
    }

    /**
     * تقييد سطور دفتر اليومية بمركز التكلفة مباشرة أو عبر انتماء القيد نفسه لمركز التكلفة
     * لضمان ظهور سطور العملاء والموردين والذمم التي قد تحمل cost_center_id = NULL على سطرها
     *
     * @param array<int, int> $costCenterIds
     */
    private function applyCostCenterEntryScope($query, array $costCenterIds): void
    {
        $query->where(function ($outer) use ($costCenterIds) {
            $outer->whereIn('journal_entry_lines.cost_center_id', $costCenterIds)
                ->orWhere(function ($nullLine) use ($costCenterIds) {
                    $nullLine->whereNull('journal_entry_lines.cost_center_id')
                        ->whereExists(function ($sub) use ($costCenterIds) {
                            $sub->select(DB::raw(1))
                                ->from('journal_entry_lines as cc_lines')
                                ->whereColumn('cc_lines.journal_entry_id', 'journal_entry_lines.journal_entry_id')
                                ->whereIn('cc_lines.cost_center_id', $costCenterIds);
                        });
                });
        });
    }

    /**
     * إرجاع معرف الكيان المساعد المقيّد به المستخدم إن كان من الكيانات الفيزيائية (خزينة / بنك / مخزن)
     */
    private function resolveScopedSubLedgerEntityId(Request $request, string $type): ?int
    {
        $user = $request->user();
        if (!$user) {
            return null;
        }

        return match ($type) {
            Treasury::class => $user->scopedTreasuryId(),
            Bank::class     => $user->scopedBankId(),
            Store::class    => $user->scopedStoreId(),
            default         => null,
        };
    }

    /**
     * منع المستخدم المقيّد بخزينة أو بنك أو مخزن من فتح كشف حساب كيان آخر
     */
    private function assertUserCanAccessSubLedgerEntity(Request $request, string $type, int $id): void
    {
        $scopedEntityId = $this->resolveScopedSubLedgerEntityId($request, $type);
        if ($scopedEntityId !== null && $id !== $scopedEntityId) {
            $label = match ($type) {
                Treasury::class => 'خزينة أخرى',
                Bank::class     => 'حساب بنكي آخر',
                Store::class    => 'مخزن آخر',
                default         => 'كيان آخر',
            };
            abort(403, "عفواً، لا يمكنك استعراض كشف حساب تابع لـ {$label}.");
        }
    }
}