<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\StoreAccountRequest;
use App\Http\Requests\Account\UpdateAccountRequest;
use App\Http\Resources\Api\AccountResource;
use App\Models\Account;
use App\Models\CostCenter;
use App\Models\FiscalYear;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function __construct()
    {
        // تطبيق حماية الصلاحيات الخاصة بـ Spatie عبر الـ Policy تلقائياً
        $this->authorizeResource(Account::class, 'account');
    }

    /**
     * عرض شجرة الحسابات كاملة (أو قائمة مسطحة اختيارياً لخدمة التقارير ونموذج القيود)
     */
    public function index(Request $request): JsonResponse
    {
        if ($request->boolean('flat')) {
            $accounts = Account::orderBy('code')->get();
            $parentIds = $accounts->pluck('parent_id')->filter()->flip()->all();

            if ($request->boolean('leaves_only')) {
                $accounts = $accounts->reject(fn (Account $account) => isset($parentIds[$account->id]))->values();
            }

            return response()->json([
                'success' => true,
                'data'    => AccountResource::collection($accounts),
            ]);
        }

        $rootAccounts = Account::with('children.children.children')
            ->whereNull('parent_id')
            ->orderBy('code')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => AccountResource::collection($rootAccounts)
        ]);
    }

    /**
     * إنشاء حساب جديد يدوي في الشجرة (للحسابات العامة والنظامية)
     */
    public function store(StoreAccountRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['opening_balance'] = 0.00;
        $data['current_balance'] = 0.00;

        $account = Account::create($data);

        return response()->json([
            'success' => true,
            'message' => 'تم إنشاء الحساب المالي في الشجرة بنجاح.',
            'data'    => new AccountResource($account)
        ], 201);
    }

    /**
     * عرض تفاصيل حساب محدد مع حساباته التابعة مباشرة
     */
    public function show(Account $account): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data'    => new AccountResource($account->load(['parent', 'children']))
        ]);
    }

    /**
     * تحديث بيانات حساب مالي في الشجرة
     */
    public function update(UpdateAccountRequest $request, Account $account): JsonResponse
    {
        $data = $request->validated();
        unset($data['opening_balance']);

        $account->update($data);

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث بيانات الحساب المالي بنجاح.',
            'data'    => new AccountResource($account)
        ]);
    }

    /**
     * حذف حساب مالي من الشجرة (ناعم)
     */
    public function destroy(Account $account): JsonResponse
    {
        // ميكانيكية حماية: منع حذف الحساب إذا كان لديه أبناء أو حركات مالية مسجلة
        if ($account->children()->exists() || $account->journalLines()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن حذف هذا الحساب لارتباطه بحسابات تابعة أو قيود مالية مسجلة بالدفاتر.'
            ], 422);
        }

        $account->delete();

        return response()->json([
            'success' => true,
            'message' => 'تم حذف الحساب المالي من الشجرة بنجاح.'
        ]);
    }

    /**
     * كشف حساب مخصص (محمي ومؤمن بالكامل ضد تسرب المحذوفات الناعمة)
     */
    public function statement(Request $request, Account $account): JsonResponse
    {
        $fiscalYear = null;
        $fiscalYearId = null;
        if ($request->filled('fiscal_year_id')) {
            $validated = $request->validate([
                'fiscal_year_id' => [
                    'integer',
                    Rule::exists('fiscal_years', 'id')->whereNull('deleted_at'),
                ],
            ]);
            $fiscalYear = FiscalYear::findOrFail($validated['fiscal_year_id']);
            $fiscalYearId = (int) $fiscalYear->id;
        }

        $costCenterIds = null;
        if ($request->filled('cost_center_id')) {
            $validatedCostCenter = $request->validate([
                'cost_center_id' => [
                    'integer',
                    Rule::exists('cost_centers', 'id')->whereNull('deleted_at'),
                ],
            ]);
            $costCenter = CostCenter::findOrFail($validatedCostCenter['cost_center_id']);
            $costCenterIds = $costCenter->getSelfAndDescendantIds();
        }

        // الفرز على مستوى قاعدة البيانات مع فرض شرط استبعاد القيود المحذوفة ناعماً لتأمين الـ Join اليدوي
        $lines = $account->journalLines()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->select('journal_entry_lines.*')
            ->whereNull('journal_entries.deleted_at') // تأمين نطاق الـ SoftDeletes ميكانيكياً
            ->when($fiscalYearId, fn ($q) => $q->where('journal_entries.fiscal_year_id', $fiscalYearId))
            ->when($costCenterIds, fn ($q) => $q->whereIn('journal_entry_lines.cost_center_id', $costCenterIds))
            ->orderBy('journal_entries.entry_date', 'asc')
            ->orderBy('journal_entries.id', 'asc')
            ->with(['journalEntry', 'subLedger', 'costCenter'])
            ->get();

        $statementData = [];
        $runningBalance = $costCenterIds ? 0.00 : (float) $account->opening_balance;

        if ($fiscalYear) {
            $priorTotals = $account->journalLines()
                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->whereNull('journal_entries.deleted_at')
                ->whereDate('journal_entries.entry_date', '<', $fiscalYear->start_date->toDateString())
                ->when($costCenterIds, fn ($q) => $q->whereIn('journal_entry_lines.cost_center_id', $costCenterIds))
                ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
                ->first();

            $priorDebit = (float) ($priorTotals->total_debit ?? 0);
            $priorCredit = (float) ($priorTotals->total_credit ?? 0);
            $runningBalance += $account->nature === 'debit'
                ? ($priorDebit - $priorCredit)
                : ($priorCredit - $priorDebit);
        }

        $periodOpeningBalance = round($runningBalance, 2);

        // بناء الأسطر واحتساب الرصيد التراكمي الماشي بناءً على الطبيعة المحاسبية
        foreach ($lines as $line) {
            $debit = (float) $line->debit;
            $credit = (float) $line->credit;

            if ($account->nature === 'debit') {
                $runningBalance += ($debit - $credit);
            } else {
                $runningBalance += ($credit - $debit);
            }

            $statementData[] = [
                'entry_number'  => $line->journalEntry->entry_number,
                'date'          => $line->journalEntry->entry_date ? $line->journalEntry->entry_date->format('Y-m-d') : null,
                'type'          => $line->journalEntry->type,
                'general_notes' => $line->journalEntry->notes,
                'line_notes'    => $line->line_notes,
                'debit'         => $debit,
                'credit'        => $credit,
                'balance'       => round($runningBalance, 2),
                'sub_ledger'    => $line->subLedger ? $line->subLedger->name : null,
                'cost_center_id'   => $line->cost_center_id,
                'cost_center_name' => $line->costCenter?->name,
            ];
        }

        return response()->json([
            'success' => true,
            'account' => [
                'id'                     => $account->id,
                'name'                   => $account->name,
                'code'                   => $account->code,
                'opening_balance'        => (float) $account->opening_balance,
                'period_opening_balance' => $periodOpeningBalance,
                'current_balance'        => (float) $account->current_balance,
            ],
            'statement' => $statementData
        ]);
    }
}
