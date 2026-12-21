<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Bank;
use App\Models\Customer;
use App\Models\ItemStock;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Treasury;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DashboardService
{
    /**
     * المحرك الرئيسي لجلب كافة مؤشرات وإحصائيات لوحة تحكم المدير الشاملة
     */
    public function getManagerStats(array $filters): array
    {
        $fromDate = isset($filters['from_date'])
            ? Carbon::parse($filters['from_date'])->startOfDay()
            : Carbon::now()->startOfMonth()->startOfDay();

        $toDate = isset($filters['to_date'])
            ? Carbon::parse($filters['to_date'])->endOfDay()
            : Carbon::now()->endOfMonth()->endOfDay();

        if ($fromDate->gt($toDate)) {
            [$fromDate, $toDate] = [$toDate->copy()->startOfDay(), $fromDate->copy()->endOfDay()];
        }

        // عدد الأيام المحدد لفحص انتهاء الصلاحية (الافتراضي 30 يوماً)
        $expiryDays = isset($filters['expiry_days']) && (int) $filters['expiry_days'] > 0
            ? min(3650, (int) $filters['expiry_days'])
            : 30;

        // نطاق مراكز التكلفة والمخازن التابعة لها (null عند عرض كل المراكز للمدير غير المقيّد)
        $costCenterIds = isset($filters['cost_center_ids']) && is_array($filters['cost_center_ids'])
            ? array_values(array_unique(array_map('intval', $filters['cost_center_ids'])))
            : null;

        $costCenterStoreIds = array_key_exists('cost_center_store_ids', $filters) && is_array($filters['cost_center_store_ids'])
            ? array_values(array_unique(array_map('intval', $filters['cost_center_store_ids'])))
            : ($costCenterIds !== null
                ? (empty($costCenterIds)
                    ? []
                    : Store::whereIn('cost_center_id', $costCenterIds)
                        ->pluck('id')
                        ->map(fn ($id) => (int) $id)
                        ->all())
                : null);

        // حساب الفترة السابقة المساوية في المدة للمقارنة ونسب النمو
        $daysCount = $fromDate->copy()->startOfDay()->diffInDays($toDate->copy()->startOfDay()) + 1;
        $prevToDate = $fromDate->copy()->subDay()->endOfDay();
        $prevFromDate = $prevToDate->copy()->subDays($daysCount - 1)->startOfDay();

        // 1. الأصناف الأكثر مبيعاً، تنبيهات حد الطلب، الأصناف قريبة الانتهاء، وأحجام الفواتير
        $topSellingItems = $this->getTopSellingItems($fromDate, $toDate, $costCenterIds);
        $reorderItems = $this->getReorderLevelItems($costCenterStoreIds);
        $expiringItems = $this->getExpiringItems($expiryDays, $costCenterStoreIds);
        $operationalStats = $this->getOperationalStats($fromDate, $toDate, $costCenterIds);

        // 2. بيانات الرسم البياني للمبيعات والمشتريات وطرق التحصيل خلال الفترة
        $salesAnalytics = $this->buildSalesAndPurchasesAnalytics($fromDate, $toDate, $daysCount, $costCenterIds);

        // 3. حساب صافي الأرباح المحاسبية (الفترة الحالية والسابقة والسلسلة الزمنية)
        $profitAnalytics = $this->buildProfitAnalytics(
            $fromDate,
            $toDate,
            $prevFromDate,
            $prevToDate,
            $salesAnalytics['bucket_keys'],
            $salesAnalytics['is_monthly'],
            $costCenterIds
        );

        // 4. إجماليات الفترة السابقة للمبيعات والمشتريات لحساب نسب النمو
        $prevNetSales = $this->calculatePeriodNetSales($prevFromDate, $prevToDate, $costCenterIds);
        $prevNetPurchases = $this->calculatePeriodNetPurchases($prevFromDate, $prevToDate, $costCenterIds);

        // 5. السيولة المتاحة والأرصدة التراكمية اللحظية (أو صافي الحركة النقدية والذمم المسندة للمركز)
        $liquidityStats = $this->getLiquidityAndBalances($fromDate, $toDate, $costCenterIds, $costCenterStoreIds);

        // 6. عدادات التنبيهات الإجرائية العاجلة
        $alerts = $this->buildOperationalAlerts(count($reorderItems), count($expiringItems), $costCenterIds);

        return [
            'date_range' => [
                'from' => $fromDate->toDateString(),
                'to'   => $toDate->toDateString(),
            ],
            'expiry_days'         => $expiryDays,
            'net_sales_amount'    => round((float) $salesAnalytics['totals']['net_sales'], 2),
            'top_selling_items'   => $topSellingItems,
            'reorder_level_items' => $reorderItems,
            'expiring_items'      => $expiringItems,
            'operational_volume'  => $operationalStats,

            // كروت المؤشرات الكبرى (KPIs) مع نسب النمو والـ Sparklines
            'kpis' => [
                'net_sales' => [
                    'value'             => round((float) $salesAnalytics['totals']['net_sales'], 2),
                    'previous_value'    => round($prevNetSales, 2),
                    'growth_percentage' => $this->calculateGrowthPercentage((float) $salesAnalytics['totals']['net_sales'], $prevNetSales),
                    'sparkline'         => $salesAnalytics['chart']['net_sales'],
                ],
                'net_profit' => [
                    'value'             => round((float) $profitAnalytics['current_net_profit'], 2),
                    'previous_value'    => round((float) $profitAnalytics['previous_net_profit'], 2),
                    'growth_percentage' => $this->calculateGrowthPercentage(
                        (float) $profitAnalytics['current_net_profit'],
                        (float) $profitAnalytics['previous_net_profit']
                    ),
                    'sparkline'         => $profitAnalytics['sparkline'],
                    'revenue'           => round((float) $profitAnalytics['current_revenue'], 2),
                    'cogs'              => round((float) $profitAnalytics['current_cogs'], 2),
                    'expenses'          => round((float) $profitAnalytics['current_expenses'], 2),
                ],
                'net_purchases' => [
                    'value'             => round((float) $salesAnalytics['totals']['net_purchases'], 2),
                    'previous_value'    => round($prevNetPurchases, 2),
                    'growth_percentage' => $this->calculateGrowthPercentage((float) $salesAnalytics['totals']['net_purchases'], $prevNetPurchases),
                    'sparkline'         => $salesAnalytics['chart']['net_purchases'],
                ],
                'total_liquidity' => $liquidityStats,
            ],

            // بيانات الرسم البياني للمبيعات خلال الفترة
            'sales_chart' => $salesAnalytics['chart'],

            // كبسولات التنبيهات الإجرائية
            'alerts' => $alerts,
        ];
    }

    /**
     * بناء السلاسل الزمنية للمبيعات والمرتجعات والمشتريات وتفصيل التحصيل خلال الفترة
     */
    private function buildSalesAndPurchasesAnalytics(Carbon $from, Carbon $to, int $daysCount, ?array $costCenterIds = null): array
    {
        $isMonthly = $daysCount > 62;
        $bucketKeys = [];
        $labels = [];

        if ($isMonthly) {
            $cursor = $from->copy()->startOfMonth();
            $endMonth = $to->copy()->startOfMonth();
            while ($cursor->lte($endMonth)) {
                $key = $cursor->format('Y-m');
                $bucketKeys[] = $key;
                $labels[] = $key;
                $cursor->addMonth();
            }
        } else {
            $period = CarbonPeriod::create($from->copy()->startOfDay(), $to->copy()->startOfDay());
            foreach ($period as $date) {
                $bucketKeys[] = $date->format('Y-m-d');
                $labels[] = $date->format('m-d');
            }
        }

        $grossSalesMap = array_fill_keys($bucketKeys, 0.0);
        $returnsMap = array_fill_keys($bucketKeys, 0.0);
        $netSalesMap = array_fill_keys($bucketKeys, 0.0);
        $netPurchasesMap = array_fill_keys($bucketKeys, 0.0);

        $cashCollected = 0.0;
        $bankCollected = 0.0;
        $creditSales = 0.0;

        $hasSplitColumns = Schema::hasColumn('sales', 'cash_amount') && Schema::hasColumn('sales', 'bank_amount');
        $selectColumns = [
            'invoice_type',
            'invoice_date',
            'grand_total',
            'payment_type',
        ];
        if ($hasSplitColumns) {
            $selectColumns[] = 'cash_amount';
            $selectColumns[] = 'bank_amount';
        }

        $sales = Sale::confirmed()
            ->whereBetween('invoice_date', [$from, $to])
            ->when($costCenterIds !== null, fn ($q) => empty($costCenterIds) ? $q->whereRaw('1 = 0') : $q->whereIn('cost_center_id', $costCenterIds))
            ->select($selectColumns)
            ->get();

        foreach ($sales as $sale) {
            $key = $isMonthly
                ? Carbon::parse($sale->invoice_date)->format('Y-m')
                : Carbon::parse($sale->invoice_date)->format('Y-m-d');

            $total = (float) ($sale->grand_total ?? 0);

            if ($sale->invoice_type === 'sale') {
                if (isset($grossSalesMap[$key])) {
                    $grossSalesMap[$key] += $total;
                    $netSalesMap[$key] += $total;
                }

                if ($hasSplitColumns && ($sale->cash_amount !== null || $sale->bank_amount !== null)) {
                    $cashPart = round((float) ($sale->cash_amount ?? 0), 2);
                    $bankPart = round((float) ($sale->bank_amount ?? 0), 2);
                    $creditPart = round(max(0.0, $total - $cashPart - $bankPart), 2);

                    $cashCollected += $cashPart;
                    $bankCollected += $bankPart;
                    $creditSales += $creditPart;
                } else {
                    if ($sale->payment_type === 'cash') {
                        $cashCollected += $total;
                    } elseif ($sale->payment_type === 'card') {
                        $bankCollected += $total;
                    } else {
                        $creditSales += $total;
                    }
                }
            } else {
                if (isset($returnsMap[$key])) {
                    $returnsMap[$key] += $total;
                    $netSalesMap[$key] -= $total;
                }

                if ($sale->payment_type === 'cash') {
                    $cashCollected -= $total;
                } elseif ($sale->payment_type === 'card') {
                    $bankCollected -= $total;
                } else {
                    $creditSales -= $total;
                }
            }
        }

        $purchases = Purchase::whereBetween('invoice_date', [$from, $to])
            ->when($costCenterIds !== null, fn ($q) => empty($costCenterIds) ? $q->whereRaw('1 = 0') : $q->whereIn('cost_center_id', $costCenterIds))
            ->select(['invoice_type', 'invoice_date', 'grand_total'])
            ->get();

        foreach ($purchases as $purchase) {
            $key = $isMonthly
                ? Carbon::parse($purchase->invoice_date)->format('Y-m')
                : Carbon::parse($purchase->invoice_date)->format('Y-m-d');

            $total = (float) ($purchase->grand_total ?? 0);
            if (isset($netPurchasesMap[$key])) {
                $netPurchasesMap[$key] += ($purchase->invoice_type === 'purchase' ? $total : -$total);
            }
        }

        $grossSeries = array_map(fn ($v) => round($v, 2), array_values($grossSalesMap));
        $returnsSeries = array_map(fn ($v) => round($v, 2), array_values($returnsMap));
        $netSalesSeries = array_map(fn ($v) => round($v, 2), array_values($netSalesMap));
        $netPurchasesSeries = array_map(fn ($v) => round($v, 2), array_values($netPurchasesMap));

        return [
            'is_monthly'  => $isMonthly,
            'bucket_keys' => $bucketKeys,
            'totals' => [
                'gross_sales'   => array_sum($grossSeries),
                'returns'       => array_sum($returnsSeries),
                'net_sales'     => array_sum($netSalesSeries),
                'net_purchases' => array_sum($netPurchasesSeries),
            ],
            'chart' => [
                'labels'        => $labels,
                'dates'         => $bucketKeys,
                'gross_sales'   => $grossSeries,
                'returns'       => $returnsSeries,
                'net_sales'     => $netSalesSeries,
                'net_purchases' => $netPurchasesSeries,
                'payment_breakdown' => [
                    'cash'   => round(max(0.0, $cashCollected), 2),
                    'bank'   => round(max(0.0, $bankCollected), 2),
                    'credit' => round(max(0.0, $creditSales), 2),
                ],
            ],
        ];
    }

    /**
     * حساب صافي الأرباح المحاسبية من دفتر اليومية (مع استبعاد قيود الأرصدة الافتتاحية)
     */
    private function buildProfitAnalytics(
        Carbon $from,
        Carbon $to,
        Carbon $prevFrom,
        Carbon $prevTo,
        array $bucketKeys,
        bool $isMonthly,
        ?array $costCenterIds = null
    ): array {
        $revenueCodes = [Account::CODE_INCOME, Account::CODE_SURPLUS_INCOME];
        $cogsCodes = [Account::CODE_COGS];
        $expenseCodes = [
            Account::CODE_EXPENSES,
            Account::CODE_SHORTAGE_EXPENSE,
            Account::CODE_DESIGN_EXPENSES,
            Account::CODE_EMPLOYEE_EXPENSES,
            Account::CODE_SALES_REP_COMMISSIONS,
        ];

        $revenueAccountIds = $this->resolveAccountTreeIds($revenueCodes);
        $cogsAccountIds = $this->resolveAccountTreeIds($cogsCodes);
        $expenseAccountIds = $this->resolveAccountTreeIds($expenseCodes);

        $allTargetIds = array_values(array_unique(array_merge(
            $revenueAccountIds,
            $cogsAccountIds,
            $expenseAccountIds
        )));

        if (empty($allTargetIds)) {
            return [
                'current_revenue'     => 0.0,
                'current_cogs'        => 0.0,
                'current_expenses'    => 0.0,
                'current_net_profit'  => 0.0,
                'previous_net_profit' => 0.0,
                'sparkline'           => array_fill(0, count($bucketKeys), 0.0),
            ];
        }

        $profitSeriesMap = array_fill_keys($bucketKeys, 0.0);
        $currentRevenue = 0.0;
        $currentCogs = 0.0;
        $currentExpenses = 0.0;

        $currentLines = JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->whereNull('journal_entries.deleted_at')
            ->whereNotIn('journal_entries.type', [JournalEntry::TYPE_OPENING_BALANCE, JournalEntry::TYPE_CLOSING])
            ->whereIn('journal_entry_lines.account_id', $allTargetIds)
            ->whereBetween('journal_entries.entry_date', [$from->toDateString(), $to->toDateString()])
            ->when($costCenterIds !== null, fn ($q) => empty($costCenterIds) ? $q->whereRaw('1 = 0') : $q->whereIn('journal_entry_lines.cost_center_id', $costCenterIds))
            ->select([
                'journal_entry_lines.account_id',
                'journal_entry_lines.debit',
                'journal_entry_lines.credit',
                'journal_entries.entry_date',
            ])
            ->get();

        foreach ($currentLines as $line) {
            $accId = (int) $line->account_id;
            $debit = (float) $line->debit;
            $credit = (float) $line->credit;
            $key = $isMonthly
                ? Carbon::parse($line->entry_date)->format('Y-m')
                : Carbon::parse($line->entry_date)->format('Y-m-d');

            $effect = 0.0;
            if (in_array($accId, $revenueAccountIds, true)) {
                $val = $credit - $debit;
                $currentRevenue += $val;
                $effect = $val;
            } elseif (in_array($accId, $cogsAccountIds, true)) {
                $val = $debit - $credit;
                $currentCogs += $val;
                $effect = -$val;
            } elseif (in_array($accId, $expenseAccountIds, true)) {
                $val = $debit - $credit;
                $currentExpenses += $val;
                $effect = -$val;
            }

            if (isset($profitSeriesMap[$key])) {
                $profitSeriesMap[$key] += $effect;
            }
        }

        $prevRevenue = 0.0;
        $prevCogs = 0.0;
        $prevExpenses = 0.0;

        $prevLines = JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->whereNull('journal_entries.deleted_at')
            ->whereNotIn('journal_entries.type', [JournalEntry::TYPE_OPENING_BALANCE, JournalEntry::TYPE_CLOSING])
            ->whereIn('journal_entry_lines.account_id', $allTargetIds)
            ->whereBetween('journal_entries.entry_date', [$prevFrom->toDateString(), $prevTo->toDateString()])
            ->when($costCenterIds !== null, fn ($q) => empty($costCenterIds) ? $q->whereRaw('1 = 0') : $q->whereIn('journal_entry_lines.cost_center_id', $costCenterIds))
            ->select([
                'journal_entry_lines.account_id',
                'journal_entry_lines.debit',
                'journal_entry_lines.credit',
            ])
            ->get();

        foreach ($prevLines as $line) {
            $accId = (int) $line->account_id;
            $debit = (float) $line->debit;
            $credit = (float) $line->credit;

            if (in_array($accId, $revenueAccountIds, true)) {
                $prevRevenue += ($credit - $debit);
            } elseif (in_array($accId, $cogsAccountIds, true)) {
                $prevCogs += ($debit - $credit);
            } elseif (in_array($accId, $expenseAccountIds, true)) {
                $prevExpenses += ($debit - $credit);
            }
        }

        $currentNetProfit = $currentRevenue - $currentCogs - $currentExpenses;
        $previousNetProfit = $prevRevenue - $prevCogs - $prevExpenses;

        return [
            'current_revenue'     => $currentRevenue,
            'current_cogs'        => $currentCogs,
            'current_expenses'    => $currentExpenses,
            'current_net_profit'  => $currentNetProfit,
            'previous_net_profit' => $previousNetProfit,
            'sparkline'           => array_map(fn ($v) => round($v, 2), array_values($profitSeriesMap)),
        ];
    }

    /**
     * جلب معرفات الحسابات وأبنائها المباشرين في شجرة الحسابات
     */
    private function resolveAccountTreeIds(array $codes): array
    {
        $rootIds = Account::whereIn('code', $codes)->pluck('id')->map(fn ($id) => (int) $id)->toArray();
        if (empty($rootIds)) {
            return [];
        }

        $childIds = Account::whereIn('parent_id', $rootIds)->pluck('id')->map(fn ($id) => (int) $id)->toArray();

        return array_values(array_unique(array_merge($rootIds, $childIds)));
    }

    /**
     * حساب صافي المبيعات لفترة محددة
     */
    private function calculatePeriodNetSales(Carbon $from, Carbon $to, ?array $costCenterIds = null): float
    {
        $result = Sale::confirmed()
            ->whereBetween('invoice_date', [$from, $to])
            ->when($costCenterIds !== null, fn ($q) => empty($costCenterIds) ? $q->whereRaw('1 = 0') : $q->whereIn('cost_center_id', $costCenterIds))
            ->selectRaw("SUM(CASE WHEN invoice_type = 'sale' THEN grand_total ELSE -grand_total END) as net_sales")
            ->first();

        return (float) ($result->net_sales ?? 0.0);
    }

    /**
     * حساب صافي المشتريات لفترة محددة
     */
    private function calculatePeriodNetPurchases(Carbon $from, Carbon $to, ?array $costCenterIds = null): float
    {
        $result = Purchase::whereBetween('invoice_date', [$from, $to])
            ->when($costCenterIds !== null, fn ($q) => empty($costCenterIds) ? $q->whereRaw('1 = 0') : $q->whereIn('cost_center_id', $costCenterIds))
            ->selectRaw("SUM(CASE WHEN invoice_type = 'purchase' THEN grand_total ELSE -grand_total END) as net_purchases")
            ->first();

        return (float) ($result->net_purchases ?? 0.0);
    }

    /**
     * جلب السيولة اللحظية في الخزائن والبنوك وإجمالي ذمم العملاء والموردين وقيمة المخزون
     * وعند التصفية بمركز تكلفة: يتحول مؤشر السيولة إلى صافي الحركة النقدية للمركز خلال الفترة (خزائن / بنوك)
     * وتُحتسب ذمم العملاء والموردين وقيمة المخزون من قيود اليومية المسندة للمركز ومخازنه
     */
    private function getLiquidityAndBalances(
        Carbon $from,
        Carbon $to,
        ?array $costCenterIds = null,
        ?array $costCenterStoreIds = null
    ): array {
        if ($costCenterIds === null) {
            $treasuriesBalance = (float) Treasury::where('is_active', true)->sum('current_balance');
            $banksBalance = (float) Bank::where('is_active', true)->sum('current_balance');
            $customersReceivables = (float) Customer::where('current_balance', '>', 0)->sum('current_balance');
            $suppliersPayables = (float) Supplier::where('current_balance', '>', 0)->sum('current_balance');
            $inventoryValue = (float) (Account::where('code', Account::CODE_INVENTORY)->value('current_balance') ?? 0.0);

            return [
                'mode'                  => 'actual_balance',
                'value'                 => round($treasuriesBalance + $banksBalance, 2),
                'treasuries_balance'    => round($treasuriesBalance, 2),
                'banks_balance'         => round($banksBalance, 2),
                'customers_receivables' => round($customersReceivables, 2),
                'suppliers_payables'    => round($suppliersPayables, 2),
                'inventory_value'       => round($inventoryValue, 2),
            ];
        }

        if (empty($costCenterIds)) {
            return [
                'mode'                  => 'period_net_flow',
                'value'                 => 0.0,
                'treasuries_balance'    => 0.0,
                'banks_balance'         => 0.0,
                'customers_receivables' => 0.0,
                'suppliers_payables'    => 0.0,
                'inventory_value'       => 0.0,
            ];
        }

        // 1. صافي الحركة النقدية للمركز خلال الفترة (باستبعاد القيود الافتتاحية والإقفال لتجنّب الأرصدة المضلّلة)
        $treasuryAccountIds = $this->resolveAccountTreeIds([Account::CODE_TREASURY]);
        $bankAccountIds = $this->resolveAccountTreeIds([Account::CODE_BANKS]);
        $cashAccountIds = array_values(array_unique(array_merge($treasuryAccountIds, $bankAccountIds)));

        $treasuriesBalance = 0.0;
        $banksBalance = 0.0;

        if (!empty($cashAccountIds)) {
            $cashLines = JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->whereNull('journal_entries.deleted_at')
                ->whereNotIn('journal_entries.type', [JournalEntry::TYPE_OPENING_BALANCE, JournalEntry::TYPE_CLOSING])
                ->whereIn('journal_entry_lines.account_id', $cashAccountIds)
                ->whereBetween('journal_entries.entry_date', [$from->toDateString(), $to->toDateString()])
                ->tap(fn ($q) => $this->applyCostCenterEntryScope($q, $costCenterIds))
                ->groupBy('journal_entry_lines.account_id')
                ->selectRaw('journal_entry_lines.account_id, COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) as net_flow')
                ->get();

            foreach ($cashLines as $row) {
                $accId = (int) $row->account_id;
                $netFlow = (float) $row->net_flow;
                if (in_array($accId, $treasuryAccountIds, true)) {
                    $treasuriesBalance += $netFlow;
                } elseif (in_array($accId, $bankAccountIds, true)) {
                    $banksBalance += $netFlow;
                }
            }
        }

        // 2. صافي مديونيات العملاء المسندة للمركز (تتطابق مع ملخص الدفتر المساعد للعملاء)
        $customerMorphType = (new Customer())->getMorphClass();
        $customersReceivables = (float) JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('customers', 'journal_entry_lines.sub_ledger_id', '=', 'customers.id')
            ->whereNull('journal_entries.deleted_at')
            ->whereNull('customers.deleted_at')
            ->where(function ($q) use ($customerMorphType) {
                $q->where('journal_entry_lines.sub_ledger_type', $customerMorphType)
                  ->orWhere('journal_entry_lines.sub_ledger_type', Customer::class);
            })
            ->whereNotNull('journal_entry_lines.sub_ledger_id')
            ->tap(fn ($q) => $this->applyCostCenterEntryScope($q, $costCenterIds))
            ->groupBy('journal_entry_lines.sub_ledger_id')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) as balance')
            ->get()
            ->sum(fn ($row) => max(0.0, (float) $row->balance));

        // 3. صافي مستحقات الموردين المسندة للمركز (طبيعة دائنة)
        $supplierMorphType = (new Supplier())->getMorphClass();
        $suppliersPayables = (float) JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('suppliers', 'journal_entry_lines.sub_ledger_id', '=', 'suppliers.id')
            ->whereNull('journal_entries.deleted_at')
            ->whereNull('suppliers.deleted_at')
            ->where(function ($q) use ($supplierMorphType) {
                $q->where('journal_entry_lines.sub_ledger_type', $supplierMorphType)
                  ->orWhere('journal_entry_lines.sub_ledger_type', Supplier::class);
            })
            ->whereNotNull('journal_entry_lines.sub_ledger_id')
            ->tap(fn ($q) => $this->applyCostCenterEntryScope($q, $costCenterIds))
            ->groupBy('journal_entry_lines.sub_ledger_id')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.credit - journal_entry_lines.debit), 0) as balance')
            ->get()
            ->sum(fn ($row) => max(0.0, (float) $row->balance));

        // 4. قيمة المخزون الدفترية للمخازن التابعة للمركز فقط
        $inventoryValue = 0.0;
        if (!empty($costCenterStoreIds)) {
            $inventoryAccountIds = $this->resolveAccountTreeIds([Account::CODE_INVENTORY]);
            if (!empty($inventoryAccountIds)) {
                $storeMorphType = (new Store())->getMorphClass();
                $inventoryTotals = JournalEntryLine::join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                    ->whereNull('journal_entries.deleted_at')
                    ->whereIn('journal_entry_lines.account_id', $inventoryAccountIds)
                    ->where(function ($q) use ($storeMorphType) {
                        $q->where('journal_entry_lines.sub_ledger_type', $storeMorphType)
                          ->orWhere('journal_entry_lines.sub_ledger_type', Store::class);
                    })
                    ->whereIn('journal_entry_lines.sub_ledger_id', $costCenterStoreIds)
                    ->selectRaw('COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) as balance')
                    ->first();

                $inventoryValue = (float) ($inventoryTotals->balance ?? 0.0);
            }
        }

        return [
            'mode'                  => 'period_net_flow',
            'value'                 => round($treasuriesBalance + $banksBalance, 2),
            'treasuries_balance'    => round($treasuriesBalance, 2),
            'banks_balance'         => round($banksBalance, 2),
            'customers_receivables' => round($customersReceivables, 2),
            'suppliers_payables'    => round($suppliersPayables, 2),
            'inventory_value'       => round($inventoryValue, 2),
        ];
    }

    /**
     * تقييد سطور دفتر اليومية بمركز التكلفة مباشرة أو عبر انتماء القيد نفسه لمركز التكلفة
     * لضمان التقاط سطور الخزائن والبنوك والعملاء والموردين التي تحمل cost_center_id = NULL
     *
     * @param  array<int, int>  $costCenterIds
     */
    private function applyCostCenterEntryScope($query, array $costCenterIds): void
    {
        if (empty($costCenterIds)) {
            $query->whereRaw('1 = 0');
            return;
        }

        $query->where(function ($outer) use ($costCenterIds) {
            $outer->whereIn('journal_entry_lines.cost_center_id', $costCenterIds)
                ->orWhere(function ($nullLine) use ($costCenterIds) {
                    $nullLine->whereNull('journal_entry_lines.cost_center_id')
                        ->whereExists(function ($sub) use ($costCenterIds) {
                            $sub->select(DB::raw(1))
                                ->from('journal_entry_lines as cc_lines')
                                ->whereColumn('cc_lines.journal_entry_id', 'journal_entry_lines.journal_entry_id')
                                ->whereNull('cc_lines.deleted_at')
                                ->whereIn('cc_lines.cost_center_id', $costCenterIds);
                        });
                });
        });
    }

    /**
     * تجميع عدادات التنبيهات الإجرائية العاجلة للمدير
     */
    private function buildOperationalAlerts(int $reorderCount, int $expiringSoonCount, ?array $costCenterIds = null): array
    {
        $overCreditCustomersCount = 0;
        if (Schema::hasColumn('customers', 'credit_limit')) {
            if ($costCenterIds === null) {
                $overCreditCustomersCount = Customer::where('credit_limit', '>', 0)
                    ->whereColumn('current_balance', '>', 'credit_limit')
                    ->count();
            } elseif (!empty($costCenterIds)) {
                $customerMorphType = (new Customer())->getMorphClass();
                // عملاء تعاملوا مع المركز وتجاوز رصيدهم الموحّد حد الائتمان (حماية ائتمانية بدون كشف أرصدة الفروع الأخرى)
                $overCreditCustomersCount = Customer::where('credit_limit', '>', 0)
                    ->whereColumn('current_balance', '>', 'credit_limit')
                    ->where(function ($q) use ($costCenterIds, $customerMorphType) {
                        $q->whereExists(function ($sub) use ($costCenterIds) {
                            $sub->select(DB::raw(1))
                                ->from('sales')
                                ->whereColumn('sales.customer_id', 'customers.id')
                                ->whereNull('sales.deleted_at')
                                ->where('sales.status', Sale::STATUS_CONFIRMED)
                                ->whereIn('sales.cost_center_id', $costCenterIds);
                        })->orWhereExists(function ($sub) use ($costCenterIds, $customerMorphType) {
                            $sub->select(DB::raw(1))
                                ->from('journal_entry_lines')
                                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                                ->whereColumn('journal_entry_lines.sub_ledger_id', 'customers.id')
                                ->where(function ($typeQuery) use ($customerMorphType) {
                                    $typeQuery->where('journal_entry_lines.sub_ledger_type', $customerMorphType)
                                        ->orWhere('journal_entry_lines.sub_ledger_type', Customer::class);
                                })
                                ->whereNull('journal_entry_lines.deleted_at')
                                ->whereNull('journal_entries.deleted_at');
                            $this->applyCostCenterEntryScope($sub, $costCenterIds);
                        });
                    })
                    ->count();
            }
        }

        return [
            'reorder_count'               => $reorderCount,
            'expiring_soon_count'         => $expiringSoonCount,
            'over_credit_customers_count' => $overCreditCustomersCount,
        ];
    }

    /**
     * حساب نسبة النمو المئوية بين فترتين بأمان
     */
    private function calculateGrowthPercentage(float $current, float $previous): float
    {
        if (abs($previous) < 0.0001) {
            if (abs($current) < 0.0001) {
                return 0.0;
            }
            return $current > 0 ? 100.0 : -100.0;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }

    /**
     * جلب الأصناف الأكثر مبيعاً خلال الفترة (حسب صافي الكمية بالوحدة الأساسية وإجمالي المبيعات)
     */
    private function getTopSellingItems(Carbon $from, Carbon $to, ?array $costCenterIds = null): array
    {
        return SaleItem::join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->join('items', 'sale_items.item_id', '=', 'items.id')
            ->leftJoin('item_units', 'sale_items.item_unit_id', '=', 'item_units.id')
            ->leftJoin('units', 'items.base_unit_id', '=', 'units.id')
            ->whereNull('sales.deleted_at')
            ->where('sales.status', Sale::STATUS_CONFIRMED)
            ->whereNull('items.deleted_at')
            ->whereBetween('sales.invoice_date', [$from, $to])
            ->when($costCenterIds !== null, fn ($q) => empty($costCenterIds) ? $q->whereRaw('1 = 0') : $q->whereIn('sales.cost_center_id', $costCenterIds))
            ->select([
                'sale_items.item_id',
                'items.name as item_name',
                'units.name as unit_name',
                DB::raw("SUM(CASE WHEN sales.invoice_type = 'sale'
                    THEN (sale_items.quantity * COALESCE(item_units.conversion_factor, 1))
                    ELSE -(sale_items.quantity * COALESCE(item_units.conversion_factor, 1))
                    END) as total_quantity"),
                DB::raw("SUM(CASE WHEN sales.invoice_type = 'sale'
                    THEN sale_items.grand_total
                    ELSE -sale_items.grand_total
                    END) as total_amount"),
            ])
            ->groupBy('sale_items.item_id', 'items.name', 'units.name')
            ->havingRaw('total_quantity > 0 OR total_amount > 0')
            ->orderByDesc('total_amount')
            ->limit(10)
            ->get()
            ->map(function ($row) {
                return [
                    'item_id'        => (int) $row->item_id,
                    'item_name'      => $row->item_name,
                    'unit_name'      => $row->unit_name ?? 'وحدة',
                    'total_quantity' => round((float) $row->total_quantity, 2),
                    'total_amount'   => round((float) $row->total_amount, 2),
                ];
            })
            ->toArray();
    }

    /**
     * جلب الأصناف التي قاربت صلاحيتها على الانتهاء (أو المنتهية بالفعل) خلال عدد الأيام المحدد
     */
    private function getExpiringItems(int $expiryDays, ?array $costCenterStoreIds = null): array
    {
        if (!Schema::hasColumn('items', 'expiry_date')) {
            return [];
        }

        if ($costCenterStoreIds !== null && empty($costCenterStoreIds)) {
            return [];
        }

        $thresholdDate = Carbon::now()->addDays($expiryDays)->endOfDay();
        $today = Carbon::now()->startOfDay();

        return ItemStock::join('items', 'item_stocks.item_id', '=', 'items.id')
            ->join('stores', 'item_stocks.store_id', '=', 'stores.id')
            ->leftJoin('units', 'items.base_unit_id', '=', 'units.id')
            ->whereNull('items.deleted_at')
            ->where('items.is_active', true)
            ->whereNotNull('items.expiry_date')
            ->where('item_stocks.current_quantity', '>', 0)
            ->whereDate('items.expiry_date', '<=', $thresholdDate)
            ->when($costCenterStoreIds !== null, fn ($q) => $q->whereIn('item_stocks.store_id', $costCenterStoreIds))
            ->orderBy('items.expiry_date', 'asc')
            ->select([
                'items.id as item_id',
                'items.name as item_name',
                'items.expiry_date',
                'stores.name as store_name',
                'units.name as unit_name',
                'item_stocks.current_quantity',
            ])
            ->get()
            ->map(function ($row) use ($today) {
                $expiryDate = Carbon::parse($row->expiry_date)->startOfDay();
                $daysRemaining = (int) $today->diffInDays($expiryDate, false);

                return [
                    'item_id'          => (int) $row->item_id,
                    'item_name'        => $row->item_name,
                    'store_name'       => $row->store_name,
                    'unit_name'        => $row->unit_name ?? 'وحدة',
                    'current_quantity' => round((float) $row->current_quantity, 2),
                    'expiry_date'      => $expiryDate->toDateString(),
                    'days_remaining'   => $daysRemaining,
                    'is_expired'       => $daysRemaining < 0,
                ];
            })
            ->toArray();
    }

    /**
     * جلب الأصناف التي تجاوزت حد الطلب الفعلي المكون مسبقاً
     */
    private function getReorderLevelItems(?array $costCenterStoreIds = null): array
    {
        if ($costCenterStoreIds !== null && empty($costCenterStoreIds)) {
            return [];
        }

        $unitPolicy = app(StoreUnitPolicyService::class);

        return ItemStock::with(['item.baseUnit', 'item.units.unit', 'store'])
            ->join('items', 'item_stocks.item_id', '=', 'items.id')
            ->join('stores', 'item_stocks.store_id', '=', 'stores.id')
            ->whereNull('items.deleted_at')
            ->where('items.is_active', true)
            ->where('item_stocks.reorder_level', '>', 0.00)
            ->whereRaw('item_stocks.current_quantity <= item_stocks.reorder_level')
            ->when($costCenterStoreIds !== null, fn ($q) => $q->whereIn('item_stocks.store_id', $costCenterStoreIds))
            ->orderBy('item_stocks.current_quantity')
            ->select([
                'item_stocks.id',
                'items.id as item_id',
                'items.name as item_name',
                'item_stocks.store_id',
                'stores.name as store_name',
                'stores.wholesale_only as store_wholesale_only',
                'item_stocks.current_quantity',
                'item_stocks.reorder_level',
            ])
            ->get()
            ->map(function ($stock) use ($unitPolicy) {
                $isWholesale = (bool) $stock->store_wholesale_only;
                $currentQty = (float) $stock->current_quantity;
                $reorderQty = (float) $stock->reorder_level;

                $displayCurrent = ($isWholesale && $stock->item && $stock->store)
                    ? $unitPolicy->formatQuantityForStore($stock->store, $stock->item, $currentQty)
                    : null;
                $displayReorder = ($isWholesale && $stock->item && $stock->store)
                    ? $unitPolicy->formatQuantityForStore($stock->store, $stock->item, $reorderQty)
                    : null;

                return [
                    'item_id'                  => $stock->item_id,
                    'item_name'                => $stock->item_name,
                    'store_name'               => $stock->store_name,
                    'store_wholesale_only'     => $isWholesale,
                    'current_quantity'         => $currentQty,
                    'reorder_level'            => $reorderQty,
                    'display_unit_name'        => $displayCurrent['unit_name'] ?? $stock->item?->baseUnit?->name,
                    'display_current_quantity' => $displayCurrent['quantity'] ?? $currentQty,
                    'display_reorder_level'    => $displayReorder['quantity'] ?? $reorderQty,
                    'display_current_label'    => $displayCurrent['label'] ?? null,
                    'display_reorder_label'    => $displayReorder['label'] ?? null,
                ];
            })
            ->toArray();
    }

    /**
     * جلب مؤشرات أحجام فواتير المبيعات والمرتجعات خلال الفترة
     */
    private function getOperationalStats(Carbon $from, Carbon $to, ?array $costCenterIds = null): array
    {
        $invoiceCounts = DB::table('sales')
            ->whereNull('deleted_at')
            ->where('status', Sale::STATUS_CONFIRMED)
            ->whereBetween('invoice_date', [$from, $to])
            ->when($costCenterIds !== null, fn ($q) => empty($costCenterIds) ? $q->whereRaw('1 = 0') : $q->whereIn('cost_center_id', $costCenterIds))
            ->select([
                DB::raw("COUNT(CASE WHEN invoice_type = 'sale' THEN 1 END) as total_sales_invoices"),
                DB::raw("COUNT(CASE WHEN invoice_type = 'return' THEN 1 END) as total_return_invoices"),
            ])
            ->first();

        return [
            'total_sales_invoices'  => (int) ($invoiceCounts->total_sales_invoices ?? 0),
            'total_return_invoices' => (int) ($invoiceCounts->total_return_invoices ?? 0),
        ];
    }
}