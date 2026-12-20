<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Sale;
use App\Models\SalesRepresentative;
use App\Models\Voucher;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SalesRepresentativeStatementService
{
    /**
     * بناء ملخص وكشف حساب مندوب مبيعات واحد وفق نفس المعادلات المعتمدة في لوحة التحكم
     * (عمولة البيع + عمولة التحصيل الفوري + عمولة سندات القبض - المرتجعات - السدادات والسلف).
     *
     * @return array{
     *     representative: SalesRepresentative,
     *     summary: array<string, float|int>,
     *     settlements: Collection<int, array<string, mixed>>,
     *     commission_items: Collection<int, array<string, mixed>>,
     *     timeline: Collection<int, array<string, mixed>>
     * }
     */
    public function buildStatement(
        SalesRepresentative $salesRepresentative,
        ?Carbon $fromDate = null,
        ?Carbon $toDate = null
    ): array {
        $repId = (int) $salesRepresentative->id;

        // 1. سجل السدادات والسلف (سندات الصرف والقبض المؤكدة المباشرة على حساب المندوب)
        $settlementsQuery = Voucher::query()
            ->confirmed()
            ->with(['treasury:id,name', 'bank:id,name', 'fundAccount:id,name'])
            ->where('sub_ledger_type', SalesRepresentative::class)
            ->where('sub_ledger_id', $repId);

        if ($fromDate !== null) {
            $settlementsQuery->where('voucher_date', '>=', $fromDate);
        }
        if ($toDate !== null) {
            $settlementsQuery->where('voucher_date', '<=', $toDate);
        }

        $settlements = $settlementsQuery
            ->orderByDesc('voucher_date')
            ->orderByDesc('id')
            ->get()
            ->map(function (Voucher $v): array {
                $fundName = $v->treasury?->name ?? $v->bank?->name ?? $v->fundAccount?->name ?? '-';
                $isPayment = $v->voucher_type === 'payment';

                return [
                    'id'               => (int) $v->id,
                    'voucher_number'   => (string) $v->voucher_number,
                    'voucher_type'     => (string) $v->voucher_type,
                    'voucher_type_lbl' => $isPayment ? 'صرف مستحقات / سلفة' : 'استرداد سلفة / قبض',
                    'voucher_date'     => $v->voucher_date?->format('Y-m-d'),
                    'amount'           => round((float) $v->amount, 2),
                    'fund_name'        => $fundName,
                    'notes'            => $v->notes,
                ];
            })
            ->values();

        // 2. فواتير المبيعات والمرتجعات المؤكدة (كمندوب بيع أو كمندوب تحصيل فوري)
        $salesQuery = Sale::query()
            ->confirmed()
            ->with(['customer:id,name'])
            ->where(function ($q) use ($repId): void {
                $q->where('sales_representative_id', $repId)
                    ->orWhere('collection_representative_id', $repId);
            })
            ->select([
                'id',
                'invoice_number',
                'invoice_type',
                'invoice_date',
                'payment_type',
                'grand_total',
                'cash_amount',
                'bank_amount',
                'sales_representative_id',
                'sales_commission_rate',
                'sales_commission_amount',
                'collection_representative_id',
                'commission_rate',
                'commission_amount',
                'customer_id',
                'notes',
            ]);

        if ($fromDate !== null) {
            $salesQuery->where('invoice_date', '>=', $fromDate);
        }
        if ($toDate !== null) {
            $salesQuery->where('invoice_date', '<=', $toDate);
        }

        $sales = $salesQuery->orderByDesc('invoice_date')->orderByDesc('id')->get();

        // 3. سندات قبض العملاء المؤكدة والمحصّلة عبر المندوب
        $receiptsQuery = Voucher::query()
            ->confirmed()
            ->with(['subLedger'])
            ->where('voucher_type', 'receipt')
            ->where('sub_ledger_type', Customer::class)
            ->where('sales_representative_id', $repId)
            ->select([
                'id',
                'voucher_number',
                'voucher_date',
                'amount',
                'commission_rate',
                'commission_amount',
                'payment_method',
                'notes',
                'sub_ledger_type',
                'sub_ledger_id',
            ]);

        if ($fromDate !== null) {
            $receiptsQuery->where('voucher_date', '>=', $fromDate);
        }
        if ($toDate !== null) {
            $receiptsQuery->where('voucher_date', '<=', $toDate);
        }

        $receipts = $receiptsQuery->orderByDesc('voucher_date')->orderByDesc('id')->get();

        $totalSalesAmount = 0.0;
        $totalReturnsAmount = 0.0;
        $totalCollectedAmount = 0.0;
        $earnedSalesCommission = 0.0;
        $earnedCollectionCommission = 0.0;
        $earnedCommission = 0.0;
        $salesInvoicesCount = 0;
        $returnsInvoicesCount = 0;

        $commissionItems = collect();

        foreach ($sales as $sale) {
            $isReturn = $sale->invoice_type === 'return';
            $grandTotal = round((float) $sale->grand_total, 2);
            $isSalesRep = (int) $sale->sales_representative_id === $repId;
            $isCollectorRep = (int) $sale->collection_representative_id === $repId;

            if ($isReturn) {
                if ($isSalesRep) {
                    $totalReturnsAmount += $grandTotal;
                    $returnsInvoicesCount++;
                }
                $collected = ($isCollectorRep && in_array($sale->payment_type, ['cash', 'card'], true))
                    ? -$grandTotal
                    : 0.0;
                $signedSalesComm = $isSalesRep ? -round((float) ($sale->sales_commission_amount ?? 0), 2) : 0.0;
                $signedCollectionComm = $isCollectorRep ? -round((float) ($sale->commission_amount ?? 0), 2) : 0.0;
            } else {
                if ($isSalesRep) {
                    $totalSalesAmount += $grandTotal;
                    $salesInvoicesCount++;
                }
                if ($isCollectorRep) {
                    if ($sale->cash_amount !== null || $sale->bank_amount !== null) {
                        $collected = round((float) ($sale->cash_amount ?? 0) + (float) ($sale->bank_amount ?? 0), 2);
                    } elseif (in_array($sale->payment_type, ['cash', 'card'], true)) {
                        $collected = $grandTotal;
                    } else {
                        $collected = 0.0;
                    }
                } else {
                    $collected = 0.0;
                }
                $signedSalesComm = $isSalesRep ? round((float) ($sale->sales_commission_amount ?? 0), 2) : 0.0;
                $signedCollectionComm = $isCollectorRep ? round((float) ($sale->commission_amount ?? 0), 2) : 0.0;
            }

            $signedTotalComm = round($signedSalesComm + $signedCollectionComm, 2);

            $totalCollectedAmount += $collected;
            $earnedSalesCommission += $signedSalesComm;
            $earnedCollectionCommission += $signedCollectionComm;
            $earnedCommission += $signedTotalComm;

            if ($isSalesRep && $isCollectorRep) {
                $commissionTypeLbl = $isReturn ? 'مرتجع (بيع + تحصيل)' : 'عمولة بيع + تحصيل';
            } elseif ($isSalesRep) {
                $commissionTypeLbl = $isReturn ? 'مرتجع مبيعات' : 'عمولة بيع';
            } else {
                $commissionTypeLbl = $isReturn ? 'مرتجع تحصيل' : 'عمولة تحصيل فوري';
            }

            $commissionItems->push([
                'source_type'                  => $isReturn ? 'return' : 'sale',
                'commission_type_lbl'          => $commissionTypeLbl,
                'source_id'                    => (int) $sale->id,
                'document_number'              => (string) $sale->invoice_number,
                'date'                         => $sale->invoice_date ? Carbon::parse($sale->invoice_date)->format('Y-m-d') : null,
                'customer_name'                => $sale->customer?->name ?? 'عميل نقدي',
                'invoice_total'                => $grandTotal,
                'collected_amount'             => round($collected, 2),
                'sales_commission_amount'      => round($signedSalesComm, 2),
                'collection_commission_amount' => round($signedCollectionComm, 2),
                'commission_amount'            => $signedTotalComm,
            ]);
        }

        foreach ($receipts as $voucher) {
            $collected = round((float) $voucher->amount, 2);
            $comm = round((float) ($voucher->commission_amount ?? 0), 2);

            $totalCollectedAmount += $collected;
            $earnedCollectionCommission += $comm;
            $earnedCommission += $comm;

            $commissionItems->push([
                'source_type'                  => 'receipt_voucher',
                'commission_type_lbl'          => 'عمولة تحصيل',
                'source_id'                    => (int) $voucher->id,
                'document_number'              => (string) $voucher->voucher_number,
                'date'                         => $voucher->voucher_date?->format('Y-m-d'),
                'customer_name'                => $voucher->subLedger?->name ?? '-',
                'invoice_total'                => $collected,
                'collected_amount'             => $collected,
                'sales_commission_amount'      => 0.0,
                'collection_commission_amount' => $comm,
                'commission_amount'            => $comm,
            ]);
        }

        $commissionItems = $commissionItems
            ->sortByDesc(fn (array $row): string => ($row['date'] ?? '0000-00-00') . '-' . str_pad((string) $row['source_id'], 10, '0', STR_PAD_LEFT))
            ->values();

        // 4. خط زمني موحد للحركات المؤثرة على رصيد المندوب (عمولات + سدادات وسلف)
        $timeline = collect();

        foreach ($commissionItems as $item) {
            if (abs((float) $item['commission_amount']) < 0.01) {
                continue;
            }

            $timeline->push([
                'date'      => $item['date'] ?? '0000-00-00',
                'sort_id'   => (int) $item['source_id'],
                'kind'      => 'commission',
                'label'     => $item['commission_type_lbl'],
                'reference' => $item['document_number'],
                'party'     => $item['customer_name'],
                'delta'     => (float) $item['commission_amount'],
            ]);
        }

        foreach ($settlements as $settlement) {
            $isPayment = $settlement['voucher_type'] === 'payment';
            // الصرف يخفض رصيد المندوب المستحق (سالب)، واسترداد السلفة يرفعه (موجب)
            $delta = $isPayment ? -((float) $settlement['amount']) : (float) $settlement['amount'];

            $timeline->push([
                'date'      => $settlement['voucher_date'] ?? '0000-00-00',
                'sort_id'   => (int) $settlement['id'],
                'kind'      => $isPayment ? 'payout' : 'recovery',
                'label'     => $settlement['voucher_type_lbl'],
                'reference' => $settlement['voucher_number'],
                'party'     => $settlement['fund_name'],
                'delta'     => round($delta, 2),
            ]);
        }

        $timeline = $timeline
            ->sortByDesc(fn (array $row): string => $row['date'] . '-' . str_pad((string) $row['sort_id'], 10, '0', STR_PAD_LEFT))
            ->values();

        $totalPaidOut = round((float) $settlements->where('voucher_type', 'payment')->sum('amount'), 2);
        $totalRecovered = round((float) $settlements->where('voucher_type', 'receipt')->sum('amount'), 2);

        return [
            'representative'   => $salesRepresentative,
            'summary'          => [
                'opening_balance'              => round((float) $salesRepresentative->opening_balance, 2),
                'current_balance'              => round((float) $salesRepresentative->current_balance, 2),
                'total_sales_amount'           => round($totalSalesAmount, 2),
                'total_returns_amount'         => round($totalReturnsAmount, 2),
                'net_sales'                    => round($totalSalesAmount - $totalReturnsAmount, 2),
                'total_collected_amount'       => round($totalCollectedAmount, 2),
                'earned_sales_commission'      => round($earnedSalesCommission, 2),
                'earned_collection_commission' => round($earnedCollectionCommission, 2),
                'earned_commission'            => round($earnedCommission, 2),
                'total_paid_out'               => $totalPaidOut,
                'total_recovered'              => $totalRecovered,
                'net_paid_out'                 => round($totalPaidOut - $totalRecovered, 2),
                'sales_invoices_count'         => $salesInvoicesCount,
                'returns_invoices_count'       => $returnsInvoicesCount,
                'receipt_vouchers_count'       => $receipts->count(),
                'settlements_count'            => $settlements->count(),
                'commission_items_count'       => $commissionItems->count(),
            ],
            'settlements'      => $settlements,
            'commission_items' => $commissionItems,
            'timeline'         => $timeline,
        ];
    }

    /**
     * ملخص أداء ومستحقات جميع المناديب النشطين (لتقارير المدير والمحاسب عبر الواتساب).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function buildAllRepresentativesSummary(?Carbon $fromDate = null, ?Carbon $toDate = null): Collection
    {
        $representatives = SalesRepresentative::query()
            ->where('is_active', true)
            ->withCount('customers')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $repIds = $representatives->pluck('id')->all();
        if (empty($repIds)) {
            return collect();
        }

        $salesQuery = DB::table('sales')
            ->whereNull('deleted_at')
            ->where('status', Sale::STATUS_CONFIRMED)
            ->whereIn('sales_representative_id', $repIds);

        if ($fromDate !== null) {
            $salesQuery->where('invoice_date', '>=', $fromDate);
        }
        if ($toDate !== null) {
            $salesQuery->where('invoice_date', '<=', $toDate);
        }

        $salesStats = $salesQuery
            ->select([
                'sales_representative_id',
                DB::raw("COALESCE(SUM(CASE WHEN invoice_type = 'sale' THEN grand_total ELSE -grand_total END), 0) as net_sales"),
                DB::raw("COALESCE(SUM(CASE WHEN invoice_type = 'sale' THEN COALESCE(sales_commission_amount, 0) ELSE -COALESCE(sales_commission_amount, 0) END), 0) as earned_sales_commission"),
            ])
            ->groupBy('sales_representative_id')
            ->get()
            ->keyBy('sales_representative_id');

        $invoiceCollectionsQuery = DB::table('sales')
            ->whereNull('deleted_at')
            ->where('status', Sale::STATUS_CONFIRMED)
            ->whereIn('collection_representative_id', $repIds);

        if ($fromDate !== null) {
            $invoiceCollectionsQuery->where('invoice_date', '>=', $fromDate);
        }
        if ($toDate !== null) {
            $invoiceCollectionsQuery->where('invoice_date', '<=', $toDate);
        }

        $invoiceCollections = $invoiceCollectionsQuery
            ->select([
                'collection_representative_id',
                DB::raw("COALESCE(SUM(CASE WHEN invoice_type = 'sale' THEN CASE WHEN cash_amount IS NOT NULL OR bank_amount IS NOT NULL THEN COALESCE(cash_amount, 0) + COALESCE(bank_amount, 0) WHEN payment_type IN ('cash', 'card') THEN grand_total ELSE 0 END WHEN invoice_type = 'return' AND payment_type IN ('cash', 'card') THEN -grand_total ELSE 0 END), 0) as invoice_collections"),
                DB::raw("COALESCE(SUM(CASE WHEN invoice_type = 'sale' THEN COALESCE(commission_amount, 0) ELSE -COALESCE(commission_amount, 0) END), 0) as invoice_collection_commission"),
            ])
            ->groupBy('collection_representative_id')
            ->get()
            ->keyBy('collection_representative_id');

        $voucherCollectionsQuery = DB::table('vouchers')
            ->whereNull('deleted_at')
            ->where('status', Voucher::STATUS_CONFIRMED)
            ->where('voucher_type', 'receipt')
            ->where('sub_ledger_type', Customer::class)
            ->whereIn('sales_representative_id', $repIds);

        if ($fromDate !== null) {
            $voucherCollectionsQuery->where('voucher_date', '>=', $fromDate);
        }
        if ($toDate !== null) {
            $voucherCollectionsQuery->where('voucher_date', '<=', $toDate);
        }

        $voucherCollections = $voucherCollectionsQuery
            ->select([
                'sales_representative_id',
                DB::raw('COALESCE(SUM(amount), 0) as vouchers_collections'),
                DB::raw('COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as vouchers_commission'),
            ])
            ->groupBy('sales_representative_id')
            ->get()
            ->keyBy('sales_representative_id');

        $customerDebts = DB::table('customers')
            ->whereNull('deleted_at')
            ->whereIn('sales_representative_id', $repIds)
            ->where('current_balance', '>', 0)
            ->select([
                'sales_representative_id',
                DB::raw('COALESCE(SUM(current_balance), 0) as total_debt'),
            ])
            ->groupBy('sales_representative_id')
            ->get()
            ->keyBy('sales_representative_id');

        return $representatives->map(function (SalesRepresentative $rep) use (
            $salesStats,
            $invoiceCollections,
            $voucherCollections,
            $customerDebts
        ): array {
            $s = $salesStats->get($rep->id);
            $c = $invoiceCollections->get($rep->id);
            $v = $voucherCollections->get($rep->id);
            $d = $customerDebts->get($rep->id);

            $netSales = round((float) ($s->net_sales ?? 0), 2);
            $netCollections = round((float) ($c->invoice_collections ?? 0) + (float) ($v->vouchers_collections ?? 0), 2);
            $earnedCommission = round(
                (float) ($s->earned_sales_commission ?? 0)
                + (float) ($c->invoice_collection_commission ?? 0)
                + (float) ($v->vouchers_commission ?? 0),
                2
            );

            return [
                'id'               => (int) $rep->id,
                'code'             => (string) $rep->code,
                'name'             => (string) $rep->name,
                'territory'        => $rep->territory,
                'customers_count'  => (int) ($rep->customers_count ?? 0),
                'customers_debt'   => round((float) ($d->total_debt ?? 0), 2),
                'net_sales'        => $netSales,
                'net_collections'  => $netCollections,
                'earned_commission' => $earnedCommission,
                'current_balance'  => round((float) $rep->current_balance, 2),
            ];
        })->sortByDesc('net_collections')->values();
    }

    /**
     * البحث عن مندوب بالاسم أو الكود أو رقم الهاتف مع تطبيع الحروف العربية.
     *
     * @return array{match: ?SalesRepresentative, ambiguous: bool, alternatives: array<int, string>}
     */
    public function findRepresentative(string $search): array
    {
        $trimmed = trim($search);
        if ($trimmed === '') {
            return ['match' => null, 'ambiguous' => false, 'alternatives' => []];
        }

        $normalized = $this->normalizeArabic($trimmed);

        $candidates = SalesRepresentative::query()
            ->where(function ($q) use ($trimmed, $normalized): void {
                $q->where('code', 'like', "%{$trimmed}%")
                    ->orWhere('name', 'like', "%{$trimmed}%")
                    ->orWhere('phone', 'like', "%{$trimmed}%")
                    ->orWhereRaw(
                        "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                        ["%{$normalized}%"]
                    );
            })
            ->orderByDesc('is_active')
            ->orderByRaw('CASE WHEN code = ? THEN 1 WHEN name = ? THEN 2 WHEN name LIKE ? THEN 3 ELSE 4 END', [
                $trimmed,
                $trimmed,
                "{$trimmed}%",
            ])
            ->limit(4)
            ->get();

        if ($candidates->isEmpty()) {
            return ['match' => null, 'ambiguous' => false, 'alternatives' => []];
        }

        /** @var SalesRepresentative $first */
        $first = $candidates->first();
        $isExact = strcasecmp((string) $first->code, $trimmed) === 0
            || $this->normalizeArabic((string) $first->name) === $normalized
            || (string) $first->phone === $trimmed;

        $ambiguous = !$isExact && $candidates->count() > 1;
        $alternatives = $ambiguous ? $candidates->slice(1)->pluck('name')->values()->all() : [];

        return [
            'match'        => $first,
            'ambiguous'    => $ambiguous,
            'alternatives' => $alternatives,
        ];
    }

    protected function normalizeArabic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }
}
