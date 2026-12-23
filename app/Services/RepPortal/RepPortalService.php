<?php

namespace App\Services\RepPortal;

use App\Models\Customer;
use App\Models\JournalEntryLine;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\SalesRepresentative;
use App\Models\Voucher;
use App\Services\InstallmentService;
use App\Services\SalesRepresentativeStatementService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * خدمة القراءة لبوابة المندوب على الجوال:
 * كل استعلام هنا مقيّد بالمندوب المرفق بالطلب، ولا يقبل معرّف المندوب من المدخلات.
 */
class RepPortalService
{
    public function __construct(
        protected InstallmentService $installmentService,
        protected SalesRepresentativeStatementService $statementService
    ) {
    }

    public function installmentsEnabled(): bool
    {
        return $this->installmentService->isEnabled();
    }

    /**
     * ملخص الشاشة الرئيسية للمندوب (أرقام الشهر الحالي ومتأخرات عملائه ومسوداته المعلقة)
     *
     * @return array<string, mixed>
     */
    public function dashboardSummary(SalesRepresentative $rep): array
    {
        $repId = (int) $rep->id;
        $today = Carbon::today();

        $customersQuery = Customer::query()->where('sales_representative_id', $repId);
        $customersCount = (clone $customersQuery)->count();
        $debtorCustomersQuery = (clone $customersQuery)->where('current_balance', '>', 0.009);

        // أرقام الشهر الحالي من نفس خدمة كشف المندوب لضمان تطابقها مع شاشة "حسابي"
        $monthStatement = $this->statementService->buildStatement(
            $rep,
            $today->copy()->startOfMonth(),
            $today->copy()->endOfDay()
        );

        $installments = null;
        if ($this->installmentsEnabled()) {
            $repInstallments = fn () => SaleInstallment::query()
                ->whereIn('customer_id', Customer::query()->select('id')->where('sales_representative_id', $repId));

            $installments = [
                'overdue_count'     => $repInstallments()->overdue()->count(),
                'overdue_amount'    => round((float) $repInstallments()->overdue()->sum('remaining_amount'), 2),
                'due_today_count'   => $repInstallments()->dueToday()->count(),
                'due_today_amount'  => round((float) $repInstallments()->dueToday()->sum('remaining_amount'), 2),
            ];
        }

        return [
            'representative' => [
                'id'              => $repId,
                'code'            => (string) $rep->code,
                'name'            => (string) $rep->name,
                'territory'       => $rep->territory,
                'current_balance' => round((float) $rep->current_balance, 2),
            ],
            'customers' => [
                'count'               => $customersCount,
                'debtors_count'       => (clone $debtorCustomersQuery)->count(),
                'receivables_amount'  => round((float) (clone $debtorCustomersQuery)->sum('current_balance'), 2),
            ],
            'month' => [
                'from'               => $today->copy()->startOfMonth()->toDateString(),
                'to'                 => $today->toDateString(),
                'net_sales'          => $monthStatement['summary']['net_sales'],
                'collected_amount'   => $monthStatement['summary']['total_collected_amount'],
                'earned_commission'  => $monthStatement['summary']['earned_commission'],
                'sales_invoices'     => $monthStatement['summary']['sales_invoices_count'],
            ],
            'installments_enabled' => $installments !== null,
            'installments'         => $installments,
            'pending_drafts' => [
                'sales' => Sale::query()->draft()->where('sales_representative_id', $repId)->count(),
                'receipts' => Voucher::query()->draft()
                    ->where('voucher_type', 'receipt')
                    ->where('sales_representative_id', $repId)
                    ->count(),
            ],
        ];
    }

    /**
     * قائمة عملاء المندوب مرتبة حسب آخر تعامل مع البحث بالاسم أو الهاتف
     *
     * @param  array{search?: string|null, only_debtors?: bool, only_overdue?: bool, per_page?: int}  $filters
     */
    public function paginateCustomers(SalesRepresentative $rep, array $filters = []): LengthAwarePaginator
    {
        $installmentsEnabled = $this->installmentsEnabled();
        $search = trim((string) ($filters['search'] ?? ''));

        $query = Customer::query()
            ->where('sales_representative_id', (int) $rep->id)
            ->withMax(['sales as last_sale_at' => fn (Builder $q) => $q->confirmed()], 'invoice_date')
            ->when($installmentsEnabled, fn (Builder $q) => $q->withSum(
                ['installments as overdue_amount' => fn (Builder $iq) => $iq->overdue()],
                'remaining_amount'
            ))
            ->when($search !== '', function (Builder $q) use ($search): void {
                $q->where(function (Builder $sq) use ($search): void {
                    $sq->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->when(!empty($filters['only_debtors']), fn (Builder $q) => $q->where('current_balance', '>', 0.009))
            ->when(
                $installmentsEnabled && !empty($filters['only_overdue']),
                fn (Builder $q) => $q->whereHas('installments', fn (Builder $iq) => $iq->overdue())
            )
            ->orderByRaw('last_sale_at IS NULL')
            ->orderByDesc('last_sale_at')
            ->orderBy('name');

        $perPage = max(5, min(50, (int) ($filters['per_page'] ?? 20)));

        return $query->paginate($perPage);
    }

    /**
     * تحصيلات المندوب (المسودات المعلقة أولاً ثم المؤكدة) مع العميل والفاتورة المستهدفة
     *
     * @param  array{status?: string|null, per_page?: int}  $filters
     */
    public function paginateReceipts(SalesRepresentative $rep, array $filters = []): LengthAwarePaginator
    {
        $status = $filters['status'] ?? null;
        $perPage = max(5, min(50, (int) ($filters['per_page'] ?? 20)));

        return Voucher::query()
            // مسودات التطبيق التي ألغاها المحاسب خلال آخر 30 يوماً تظهر في "الكل" فقط حتى لا تختفي بصمت
            ->when($status === null, fn (Builder $q) => $q->withTrashed()->where(function (Builder $sq): void {
                $sq->whereNull('deleted_at')
                    ->orWhere(function (Builder $cq): void {
                        $cq->where('status', Voucher::STATUS_DRAFT)
                            ->where('source', Voucher::SOURCE_REP_APP)
                            ->where('deleted_at', '>=', now()->subDays(30));
                    });
            }))
            ->where('voucher_type', 'receipt')
            ->where('sales_representative_id', (int) $rep->id)
            ->when(in_array($status, [Voucher::STATUS_DRAFT, Voucher::STATUS_CONFIRMED], true), fn (Builder $q) => $q->where('status', $status))
            ->with(['subLedger', 'targetSale:id,invoice_number'])
            ->orderByRaw('CASE WHEN deleted_at IS NULL AND status = ? THEN 0 ELSE 1 END', [Voucher::STATUS_DRAFT])
            ->orderByDesc('voucher_date')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * طلباتي: فواتير مبيعات المندوب (المسودات بانتظار الاعتماد أولاً ثم المعتمدة)
     */
    public function paginateSales(SalesRepresentative $rep, array $filters = []): LengthAwarePaginator
    {
        $status = $filters['status'] ?? null;
        $perPage = max(5, min(50, (int) ($filters['per_page'] ?? 20)));

        return Sale::query()
            ->where('invoice_type', 'sale')
            ->where('sales_representative_id', (int) $rep->id)
            ->when(in_array($status, [Sale::STATUS_DRAFT, Sale::STATUS_CONFIRMED], true), fn (Builder $q) => $q->where('status', $status))
            ->with(['customer:id,name,phone'])
            ->withCount('items')
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [Sale::STATUS_DRAFT])
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * تفاصيل بطاقة العميل: فواتيره المفتوحة بأقساطها، وآخر فواتيره وسنداته (بما فيها المسودات المعلقة)
     *
     * @return array{
     *     customer: Customer,
     *     open_invoices: EloquentCollection<int, Sale>,
     *     recent_sales: EloquentCollection<int, Sale>,
     *     recent_receipts: EloquentCollection<int, Voucher>
     * }
     */
    public function customerDetails(Customer $customer): array
    {
        $installmentsEnabled = $this->installmentsEnabled();

        if ($installmentsEnabled) {
            $customer->loadSum(['installments as overdue_amount' => fn (Builder $q) => $q->overdue()], 'remaining_amount');
        }
        $customer->loadMax(['sales as last_sale_at' => fn (Builder $q) => $q->confirmed()], 'invoice_date');
        $customer->loadMissing('priceList:id,name');

        // تحصيلات لم يؤكدها المحاسب بعد (لا تظهر في الرصيد حتى التأكيد): تُعرض للمندوب منعاً للالتباس مع العميل
        $customer->setAttribute('pending_receipts_amount', round((float) Voucher::query()
            ->draft()
            ->where('voucher_type', 'receipt')
            ->where('sub_ledger_type', Customer::class)
            ->where('sub_ledger_id', $customer->id)
            ->sum('amount'), 2));

        $openInvoices = new EloquentCollection();
        if ($installmentsEnabled) {
            $openInvoices = Sale::query()
                ->confirmed()
                ->where('customer_id', $customer->id)
                ->whereHas('installments', fn (Builder $q) => $q->unpaid())
                ->with(['installments' => fn ($q) => $q->orderBy('installment_number')])
                ->withSum(
                    ['targetedVouchers as pending_collection_amount' => fn (Builder $q) => $q->draft()->where('voucher_type', 'receipt')],
                    'amount'
                )
                ->orderBy('invoice_date')
                ->orderBy('id')
                ->get();
        }

        $recentSales = Sale::query()
            ->where('customer_id', $customer->id)
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $recentReceipts = Voucher::query()
            ->where('voucher_type', 'receipt')
            ->where('sub_ledger_type', Customer::class)
            ->where('sub_ledger_id', $customer->id)
            ->with('targetSale:id,invoice_number')
            ->orderByDesc('voucher_date')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        return [
            'customer'        => $customer,
            'open_invoices'   => $openInvoices,
            'recent_sales'    => $recentSales,
            'recent_receipts' => $recentReceipts,
        ];
    }

    /**
     * كشف حساب العميل المبسّط للجوال من قيود الأستاذ المساعد (المصدر المحاسبي الفعلي للرصيد)
     *
     * @return array{summary: array<string, float|string|null>, lines: array<int, array<string, mixed>>}
     */
    public function customerStatement(Customer $customer, ?Carbon $fromDate, ?Carbon $toDate): array
    {
        $baseQuery = fn () => JournalEntryLine::query()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->whereNull('journal_entries.deleted_at')
            ->where('journal_entry_lines.sub_ledger_type', Customer::class)
            ->where('journal_entry_lines.sub_ledger_id', $customer->id);

        // العميل حساب مدين بطبيعته: الرصيد = المدين - الدائن
        $openingBalance = 0.0;
        if ($fromDate !== null) {
            $opening = $baseQuery()
                ->whereDate('journal_entries.entry_date', '<', $fromDate->toDateString())
                ->selectRaw('COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
                ->first();
            $openingBalance = (float) ($opening->total_debit ?? 0) - (float) ($opening->total_credit ?? 0);
        }

        $lines = $baseQuery()
            ->when($fromDate, fn ($q) => $q->whereDate('journal_entries.entry_date', '>=', $fromDate->toDateString()))
            ->when($toDate, fn ($q) => $q->whereDate('journal_entries.entry_date', '<=', $toDate->toDateString()))
            ->with([
                'journalEntry:id,entry_number,entry_date,notes',
                'journalEntry.sale:id,journal_entry_id,invoice_number,invoice_type',
                'journalEntry.voucher:id,journal_entry_id,voucher_number,voucher_type,payment_method',
            ])
            ->orderBy('journal_entries.entry_date')
            ->orderBy('journal_entry_lines.id')
            ->select('journal_entry_lines.*')
            ->get();

        $running = $openingBalance;
        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $rows = [];

        foreach ($lines as $line) {
            $debit = round((float) $line->debit, 2);
            $credit = round((float) $line->credit, 2);
            $totalDebit += $debit;
            $totalCredit += $credit;
            $running += $debit - $credit;

            $entry = $line->journalEntry;
            [$sourceType, $sourceId, $description] = $this->describeStatementSource($entry, $line->line_notes);

            $rows[] = [
                'id'          => (int) $line->id,
                'date'        => $entry?->entry_date?->format('Y-m-d'),
                'description' => $description,
                'source_type' => $sourceType,
                'source_id'   => $sourceId,
                'debit'       => $debit,
                'credit'      => $credit,
                'balance'     => round($running, 2),
            ];
        }

        return [
            'summary' => [
                'from_date'       => $fromDate?->toDateString(),
                'to_date'         => $toDate?->toDateString(),
                'opening_balance' => round($openingBalance, 2),
                'total_debit'     => round($totalDebit, 2),
                'total_credit'    => round($totalCredit, 2),
                'closing_balance' => round($running, 2),
            ],
            'lines' => $rows,
        ];
    }

    /**
     * كشف حساب المندوب نفسه (عمولاته وتحصيلاته وسداداته) من الخدمة المعتمدة دون تكرار منطقها
     *
     * @return array<string, mixed>
     */
    public function representativeStatement(SalesRepresentative $rep, ?Carbon $fromDate, ?Carbon $toDate): array
    {
        $statement = $this->statementService->buildStatement($rep, $fromDate, $toDate);

        return [
            'from_date'        => $fromDate?->toDateString(),
            'to_date'          => $toDate?->toDateString(),
            'summary'          => $statement['summary'],
            'timeline'         => $statement['timeline']->values()->all(),
            'commission_items' => $statement['commission_items']->values()->all(),
        ];
    }

    /**
     * وصف حركة الكشف بلغة مفهومة للمندوب (فاتورة / مرتجع / سند قبض / قيد)
     *
     * @return array{0: string|null, 1: int|null, 2: string}
     */
    protected function describeStatementSource($entry, ?string $lineNotes): array
    {
        if ($entry?->sale) {
            $isReturn = $entry->sale->invoice_type === 'return';

            return [
                $isReturn ? 'return' : 'sale',
                (int) $entry->sale->id,
                ($isReturn ? 'مرتجع مبيعات رقم ' : 'فاتورة مبيعات رقم ') . $entry->sale->invoice_number,
            ];
        }

        if ($entry?->voucher) {
            $isReceipt = $entry->voucher->voucher_type === 'receipt';
            $method = $entry->voucher->payment_method === 'bank' ? 'بنكي' : 'نقدي';

            return [
                $isReceipt ? 'receipt' : 'payment',
                (int) $entry->voucher->id,
                ($isReceipt ? 'سداد ' : 'صرف ') . $method . ' - سند رقم ' . $entry->voucher->voucher_number,
            ];
        }

        $notes = trim((string) ($lineNotes ?? $entry?->notes ?? ''));

        return [
            'journal',
            null,
            $notes !== '' ? $notes : 'قيد يومية رقم ' . ($entry?->entry_number ?? '-'),
        ];
    }
}
