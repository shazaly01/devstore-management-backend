<?php

namespace App\Services\WhatsApp\Handlers;

use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppCostCenterResolverService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SalesQueryHandler implements QueryHandlerInterface
{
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
        return 'sales_report';
    }

    public function getDescription(): string
    {
        return 'استعلام عن المبيعات وعدد الفواتير حسب الفترة أو مركز التكلفة (الفرع).';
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

        try {
            $salesData = $this->querySalesData($periodConfig['start_date'], $periodConfig['end_date'], $costCenterIds);

            $totalSales    = (float) ($salesData->total_amount ?? 0);
            $totalInvoices = (int) ($salesData->invoice_count ?? 0);
            $totalCash     = (float) ($salesData->cash_amount ?? 0);
            $totalCard     = (float) ($salesData->card_amount ?? 0);
            $totalCredit   = (float) ($salesData->credit_amount ?? 0);

            if ($totalInvoices === 0) {
                $subtitle = $scopeLabel !== null
                    ? "{$periodConfig['title']} · {$scopeLabel}"
                    : $periodConfig['title'];

                return $this->fmt->card([
                    $this->fmt->header('📊', 'تقرير المبيعات', $subtitle),
                    'ما في فواتير مبيعات مؤكدة في الفترة دي.',
                    'جرّب: ' . $this->fmt->code('مبيعات اليوم') . ' أو ' . $this->fmt->code('مبيعات هذا الشهر'),
                ]);
            }

            $subtitle = $scopeLabel !== null
                ? "{$periodConfig['title']} · {$scopeLabel}"
                : $periodConfig['title'];

            // الجواب أولاً: الإجمالي وعدد الفواتير والمقارنة بأمس في سطرين
            $countLine = "من {$totalInvoices} فاتورة";
            if ($periodConfig['is_today']) {
                $yesterdayDate  = now()->subDay()->format('Y-m-d');
                $yesterdayData  = $this->querySalesData($yesterdayDate, $yesterdayDate, $costCenterIds);
                $yesterdayTotal = (float) ($yesterdayData->total_amount ?? 0);
                $countLine     .= ' · ' . $this->buildComparisonText($totalSales, $yesterdayTotal);
            }

            $summaryLines = [
                'الإجمالي ' . $this->fmt->bold($this->fmt->money($totalSales)),
                $countLine,
            ];

            $paymentLines = [
                '💵 كاش: ' . $this->fmt->money($totalCash, false),
                '🏦 بنك: ' . $this->fmt->money($totalCard, false),
                '📝 آجل: ' . $this->fmt->money($totalCredit, false),
            ];

            $sections = [
                $this->fmt->header('📊', 'تقرير المبيعات', $subtitle),
                implode("\n", $summaryLines),
                implode("\n", $paymentLines),
            ];

            // توزيع حسب مراكز التكلفة عند الاستعلام العام وتوفر أكثر من مركز
            if (empty($costCenterIds) && $this->costCenters->hasCostCenters()) {
                $breakdown = $this->queryCostCenterBreakdown($periodConfig['start_date'], $periodConfig['end_date']);
                if (count($breakdown) > 1) {
                    $lines = [$this->fmt->bold('حسب مراكز التكلفة:')];
                    foreach ($breakdown as $row) {
                        $lines[] = "• {$row['label']}: " . $this->fmt->money($row['total']) . " ({$row['count']})";
                    }
                    $sections[] = implode("\n", $lines);
                }
            }

            return $this->fmt->card($sections);
        } catch (Throwable $e) {
            Log::error('SalesQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج تقرير المبيعات حالياً، يرجى المحاولة لاحقاً.';
        }
    }

    /**
     * تحديد النطاق الزمني والعنوان المختصر لشاشة الهاتف.
     *
     * @return array{start_date: string, end_date: string, title: string, is_today: bool}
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
                'is_today'   => false,
            ];
        }

        if ($period === 'this_month') {
            return [
                'start_date' => now()->startOfMonth()->format('Y-m-d'),
                'end_date'   => now()->format('Y-m-d'),
                'title'      => 'الشهر الحالي (' . now()->locale('ar')->isoFormat('MMMM YYYY') . ')',
                'is_today'   => false,
            ];
        }

        if ($period === 'last_week') {
            $start = now()->subWeek()->startOfWeek();
            $end   = now()->subWeek()->endOfWeek();

            return [
                'start_date' => $start->format('Y-m-d'),
                'end_date'   => $end->format('Y-m-d'),
                'title'      => 'الأسبوع الماضي (' . $start->format('m/d') . ' - ' . $end->format('m/d') . ')',
                'is_today'   => false,
            ];
        }

        if ($period === 'this_week') {
            $start = now()->startOfWeek();

            return [
                'start_date' => $start->format('Y-m-d'),
                'end_date'   => now()->format('Y-m-d'),
                'title'      => 'الأسبوع الحالي (' . $start->format('m/d') . ' - ' . now()->format('m/d') . ')',
                'is_today'   => false,
            ];
        }

        if ($period === 'yesterday') {
            $yesterday = now()->subDay()->format('Y-m-d');

            return [
                'start_date' => $yesterday,
                'end_date'   => $yesterday,
                'title'      => 'أمس · ' . $this->fmt->friendlyDate($yesterday),
                'is_today'   => false,
            ];
        }

        try {
            $targetDate = $rawDate ? Carbon::parse($rawDate)->format('Y-m-d') : now()->format('Y-m-d');
        } catch (Throwable) {
            $targetDate = now()->format('Y-m-d');
        }

        $isToday      = ($targetDate === now()->format('Y-m-d'));
        $displayDate  = $this->fmt->friendlyDate($targetDate);
        $displayTitle = $isToday
            ? "اليوم · {$displayDate}"
            : ($targetDate === now()->subDay()->format('Y-m-d') ? "أمس · {$displayDate}" : $displayDate);

        return [
            'start_date' => $targetDate,
            'end_date'   => $targetDate,
            'title'      => $displayTitle,
            'is_today'   => $isToday,
        ];
    }

    /**
     * @param  array<int, int>  $costCenterIds
     */
    protected function querySalesData(string $startDate, string $endDate, array $costCenterIds = [])
    {
        return DB::table('sales')
            ->whereNull('deleted_at')
            ->where('status', 'confirmed')
            ->when(!empty($costCenterIds), fn ($q) => $q->whereIn('cost_center_id', $costCenterIds))
            ->where(function ($q) use ($startDate, $endDate): void {
                if ($startDate === $endDate) {
                    $q->whereDate('invoice_date', $startDate)
                        ->orWhereDate('created_at', $startDate);
                } else {
                    $q->whereBetween('invoice_date', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
                        ->orWhereBetween('created_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
                }
            })
            ->selectRaw("
                COALESCE(SUM(grand_total), 0) as total_amount,
                COUNT(id) as invoice_count,
                COALESCE(SUM(CASE WHEN payment_type = 'cash' THEN grand_total ELSE 0 END), 0) as cash_amount,
                COALESCE(SUM(CASE WHEN payment_type IN ('card', 'bank', 'transfer') THEN grand_total ELSE 0 END), 0) as card_amount,
                COALESCE(SUM(CASE WHEN payment_type NOT IN ('cash', 'card', 'bank', 'transfer') THEN grand_total ELSE 0 END), 0) as credit_amount
            ")
            ->first();
    }

    /**
     * @return array<int, array{label: string, total: float, count: int}>
     */
    protected function queryCostCenterBreakdown(string $startDate, string $endDate): array
    {
        $names = $this->costCenters->getActiveNamesMap();

        $rows = DB::table('sales')
            ->whereNull('deleted_at')
            ->where('status', 'confirmed')
            ->where(function ($q) use ($startDate, $endDate): void {
                if ($startDate === $endDate) {
                    $q->whereDate('invoice_date', $startDate)
                        ->orWhereDate('created_at', $startDate);
                } else {
                    $q->whereBetween('invoice_date', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
                        ->orWhereBetween('created_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
                }
            })
            ->groupBy('cost_center_id')
            ->selectRaw('cost_center_id, COALESCE(SUM(grand_total), 0) as total_amount, COUNT(id) as invoice_count')
            ->orderByDesc('total_amount')
            ->limit(10)
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $ccId     = $row->cost_center_id !== null ? (int) $row->cost_center_id : null;
            $label    = $ccId !== null ? (string) ($names->get($ccId) ?? "مركز #{$ccId}") : 'غير مرتبط بمركز';
            $result[] = [
                'label' => $label,
                'total' => (float) $row->total_amount,
                'count' => (int) $row->invoice_count,
            ];
        }

        return $result;
    }

    protected function buildComparisonText(float $todayTotal, float $yesterdayTotal): string
    {
        if ($yesterdayTotal <= 0) {
            return 'أمس ما كان في مبيعات';
        }

        $diff    = $todayTotal - $yesterdayTotal;
        $percent = abs(($diff / $yesterdayTotal) * 100);

        if (abs($diff) < 0.0001) {
            return 'زي أمس بالظبط';
        }

        return $diff > 0
            ? '📈 أعلى من أمس بـ ' . $this->fmt->percent($percent)
            : '📉 أقل من أمس بـ ' . $this->fmt->percent($percent);
    }
}
