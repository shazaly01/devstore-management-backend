<?php

namespace App\Services\WhatsApp\Handlers;

use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppCostCenterResolverService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExpensesQueryHandler implements QueryHandlerInterface
{
    protected const MAX_CATEGORIES = 10;

    protected WhatsAppMessageFormatter $fmt;
    protected WhatsAppCostCenterResolverService $costCenters;

    public function __construct(
        ?WhatsAppMessageFormatter $fmt = null,
        ?WhatsAppCostCenterResolverService $costCenters = null
    ) {
        $this->fmt         = $fmt ?? app(WhatsAppMessageFormatter::class);
        $this->costCenters = $costCenters ?? app(WhatsAppCostCenterResolverService::class);
    }

    public function getIntentName(): string
    {
        return 'expenses_summary';
    }

    public function getDescription(): string
    {
        return 'استعلام عن ملخص المصروفات حسب الفترة أو مركز التكلفة (الفرع) مصنفة حسب البنود.';
    }

    public function handle(array $parsedIntent): string
    {
        $rawCenter = $parsedIntent['cost_center'] ?? $parsedIntent['branch'] ?? null;
        $resolved  = $this->costCenters->resolve(is_string($rawCenter) ? $rawCenter : null);

        if ($resolved['not_found'] && $resolved['query'] !== null) {
            return $this->costCenters->notFoundMessage($resolved['query']);
        }

        $periodConfig  = $this->resolveDateRange($parsedIntent);
        $costCenterIds = $resolved['ids'];
        $scopeLabel    = $resolved['cost_center']?->name;
        $subtitle      = $scopeLabel !== null
            ? "{$periodConfig['title']} · {$scopeLabel}"
            : $periodConfig['title'];

        try {
            $data = $this->queryExpensesData($periodConfig['start_date'], $periodConfig['end_date'], $costCenterIds);

            if ($data['total_amount'] <= 0) {
                return $this->fmt->joinSections([
                    $this->fmt->header('💸', 'تقرير المصروفات', $subtitle),
                    'لا توجد سندات صرف أو مصروفات مسجلة في هذه الفترة.',
                ]);
            }

            $summary = implode("\n", [
                'الإجمالي: ' . $this->fmt->bold($this->fmt->money($data['total_amount'])),
                "السندات: {$data['vouchers_count']}",
            ]);

            $catLines = [$this->fmt->bold('توزيع البنود:')];
            $visible  = array_slice($data['breakdown'], 0, self::MAX_CATEGORIES, true);
            $hidden   = array_slice($data['breakdown'], self::MAX_CATEGORIES, null, true);

            foreach ($visible as $category => $amount) {
                $percent    = $data['total_amount'] > 0 ? ($amount / $data['total_amount']) * 100 : 0.0;
                $catLines[] = '• ' . $this->fmt->bold((string) $category) . ': ' . $this->fmt->money($amount) . ' (' . $this->fmt->percent($percent) . ')';
            }

            if (!empty($hidden)) {
                $otherSum   = array_sum($hidden);
                $otherCount = count($hidden);
                $otherPct   = $data['total_amount'] > 0 ? ($otherSum / $data['total_amount']) * 100 : 0.0;
                $catLines[] = "• بنود أخرى ({$otherCount}): " . $this->fmt->money($otherSum) . ' (' . $this->fmt->percent($otherPct) . ')';
            }

            $sections = [
                $this->fmt->header('💸', 'تقرير المصروفات', $subtitle),
                $summary,
                implode("\n", $catLines),
            ];

            if (empty($costCenterIds) && $this->costCenters->hasCostCenters() && count($data['by_cost_center']) > 1) {
                $ccLines = [$this->fmt->bold('حسب مراكز التكلفة:')];
                foreach ($data['by_cost_center'] as $row) {
                    $ccLines[] = "• {$row['label']}: " . $this->fmt->money($row['total']);
                }
                $sections[] = implode("\n", $ccLines);
            }

            return $this->fmt->joinSections($sections);
        } catch (Throwable $e) {
            Log::error('ExpensesQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج تقرير المصروفات حالياً، يرجى المحاولة لاحقاً.';
        }
    }

    /**
     * @return array{start_date: string, end_date: string, title: string}
     */
    protected function resolveDateRange(array $parsedIntent): array
    {
        $period  = $parsedIntent['period'] ?? null;
        $rawDate = $parsedIntent['date'] ?? null;

        if ($period === 'last_month') {
            $lastMonth = now()->subMonth();

            return [
                'start_date' => $lastMonth->copy()->startOfMonth()->format('Y-m-d'),
                'end_date'   => $lastMonth->copy()->endOfMonth()->format('Y-m-d'),
                'title'      => 'الشهر الماضي (' . $lastMonth->locale('ar')->isoFormat('MMMM YYYY') . ')',
            ];
        }

        if ($period === 'this_month') {
            return [
                'start_date' => now()->startOfMonth()->format('Y-m-d'),
                'end_date'   => now()->format('Y-m-d'),
                'title'      => 'الشهر الحالي (' . now()->locale('ar')->isoFormat('MMMM YYYY') . ')',
            ];
        }

        if ($period === 'last_week') {
            $start = now()->subWeek()->startOfWeek();
            $end   = now()->subWeek()->endOfWeek();

            return [
                'start_date' => $start->format('Y-m-d'),
                'end_date'   => $end->format('Y-m-d'),
                'title'      => 'الأسبوع الماضي (' . $start->format('m/d') . ' - ' . $end->format('m/d') . ')',
            ];
        }

        if ($period === 'this_week') {
            $start = now()->startOfWeek();

            return [
                'start_date' => $start->format('Y-m-d'),
                'end_date'   => now()->format('Y-m-d'),
                'title'      => 'الأسبوع الحالي (' . $start->format('m/d') . ' - ' . now()->format('m/d') . ')',
            ];
        }

        if ($period === 'yesterday') {
            $yesterday = now()->subDay()->format('Y-m-d');

            return [
                'start_date' => $yesterday,
                'end_date'   => $yesterday,
                'title'      => 'أمس (' . Carbon::parse($yesterday)->format('Y/m/d') . ')',
            ];
        }

        try {
            $targetDate = $rawDate ? Carbon::parse($rawDate)->format('Y-m-d') : now()->format('Y-m-d');
        } catch (Throwable) {
            $targetDate = now()->format('Y-m-d');
        }

        $displayDate  = Carbon::parse($targetDate)->format('Y/m/d');
        $displayTitle = $targetDate === now()->format('Y-m-d')
            ? "اليوم ({$displayDate})"
            : ($targetDate === now()->subDay()->format('Y-m-d') ? "أمس ({$displayDate})" : $displayDate);

        return [
            'start_date' => $targetDate,
            'end_date'   => $targetDate,
            'title'      => $displayTitle,
        ];
    }

    /**
     * @param  array<int, int>  $costCenterIds
     * @return array{total_amount: float, vouchers_count: int, breakdown: array<string, float>, by_cost_center: array<int, array{label: string, total: float}>}
     */
    protected function queryExpensesData(string $startDate, string $endDate, array $costCenterIds = []): array
    {
        $rows = DB::table('vouchers')
            ->whereNull('vouchers.deleted_at')
            ->where('vouchers.status', 'confirmed')
            ->where('vouchers.voucher_type', 'payment')
            ->when(!empty($costCenterIds), fn ($q) => $q->whereIn('vouchers.cost_center_id', $costCenterIds))
            ->where(function ($q): void {
                $q->where('vouchers.sub_ledger_type', 'like', '%Expense%')
                    ->orWhere('vouchers.sub_ledger_type', 'expense');
            })
            ->where(function ($q) use ($startDate, $endDate): void {
                if ($startDate === $endDate) {
                    $q->whereDate('vouchers.voucher_date', $startDate)
                        ->orWhereDate('vouchers.created_at', $startDate);
                } else {
                    $q->whereBetween('vouchers.voucher_date', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
                        ->orWhereBetween('vouchers.created_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
                }
            })
            ->leftJoin('expenses', 'vouchers.sub_ledger_id', '=', 'expenses.id')
            ->select(
                'vouchers.amount',
                'vouchers.cost_center_id',
                'expenses.name as expense_name'
            )
            ->get();

        $totalAmount = 0.0;
        $breakdown   = [];
        $ccTotals    = [];

        foreach ($rows as $row) {
            $amount       = (float) $row->amount;
            $totalAmount += $amount;

            $catName             = $row->expense_name ?: 'مصروفات عامة ونثرية';
            $breakdown[$catName] = ($breakdown[$catName] ?? 0.0) + $amount;

            $ccKey            = $row->cost_center_id !== null ? (int) $row->cost_center_id : 0;
            $ccTotals[$ccKey] = ($ccTotals[$ccKey] ?? 0.0) + $amount;
        }

        arsort($breakdown);
        arsort($ccTotals);

        $ccNames      = $this->costCenters->getActiveNamesMap();
        $byCostCenter = [];
        foreach ($ccTotals as $ccId => $total) {
            $label          = $ccId > 0 ? (string) ($ccNames->get($ccId) ?? "مركز #{$ccId}") : 'غير مرتبط بمركز';
            $byCostCenter[] = ['label' => $label, 'total' => $total];
        }

        return [
            'total_amount'   => $totalAmount,
            'vouchers_count' => $rows->count(),
            'breakdown'      => $breakdown,
            'by_cost_center' => array_slice($byCostCenter, 0, 10),
        ];
    }
}
