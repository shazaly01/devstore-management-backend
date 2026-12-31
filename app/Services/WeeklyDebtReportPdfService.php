<?php

namespace App\Services;

use App\Models\Setting;
use Carbon\Carbon;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class WeeklyDebtReportPdfService
{
    public function __construct(
        protected CompanyLogoService $logoService
    ) {}

    /**
     * توليد تقرير الأقساط المجدولة الأسبوعي كملف PDF في الذاكرة دون تخزينه على السيرفر
     *
     * @param  array<string, mixed>  $report  مخرجات InstallmentService::getWeeklyDebtReport
     */
    public function render(array $report): string
    {
        $companyName = Setting::get('company_name') ?: config('app.name');

        $dueInstallments = $this->collectDueInstallments($report);

        $html = view('reports.weekly-debt', [
            'companyName'     => $companyName,
            'logoPath'        => $this->logoService->getAbsolutePath(),
            'reportDate'      => $report['report_date'],
            'weekEnd'         => $report['week_end'],
            'issuedAt'        => Carbon::now(config('app.backup_timezone'))->format('Y-m-d H:i'),
            'totals'          => $report['totals'],
            'customers'       => $report['customers'],
            'dueInstallments' => $dueInstallments,
            'highlights'      => $this->buildHighlights($report, $dueInstallments),
        ])->render();

        $mpdf = new Mpdf([
            'mode'             => 'utf-8',
            'format'           => 'A4',
            'orientation'      => 'P',
            'margin_left'      => 10,
            'margin_right'     => 10,
            'margin_top'       => 10,
            'margin_bottom'    => 16,
            'margin_footer'    => 6,
            'default_font'     => 'xbriyaz',
            'autoScriptToLang' => true,
            'tempDir'          => storage_path('app/temp-mpdf'),
        ]);

        $mpdf->SetDirectionality('rtl');
        $mpdf->SetTitle("تقرير الأقساط المجدولة الأسبوعي - {$report['report_date']}");
        $mpdf->SetAuthor((string) $companyName);
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    /**
     * الأقساط المطلوب تحصيلها (المتأخرة والمستحقة حتى نهاية الفترة) من الأقدم استحقاقاً إلى الأحدث
     *
     * @param  array<string, mixed>  $report
     * @return array<int, array<string, mixed>>
     */
    protected function collectDueInstallments(array $report): array
    {
        $reportDate = Carbon::parse($report['report_date']);
        $notedSales = [];

        return collect($report['customers'])
            ->flatMap(fn (array $customer) => collect($customer['installments'])
                ->filter(fn (array $inst) => $inst['due_date'] <= $report['week_end'])
                ->map(fn (array $inst) => [
                    'sale_id'            => $inst['sale_id'],
                    'customer_name'      => $customer['customer_name'],
                    'invoice_number'     => $inst['invoice_number'],
                    'label'              => $inst['label'],
                    'due_date'           => $inst['due_date'],
                    'days_until_due'     => (int) $reportDate->diffInDays(Carbon::parse($inst['due_date']), false),
                    'remaining_amount'   => $inst['remaining_amount'],
                    'pending_rep_amount' => $inst['pending_rep_collection_amount'],
                ]))
            ->sortBy([['due_date', 'asc'], ['customer_name', 'asc']])
            ->values()
            ->map(function (array $inst) use (&$notedSales) {
                // تحصيل المندوب مسجل على الفاتورة كلها، فيُذكر مرة واحدة عند أول قسط منها
                if (in_array($inst['sale_id'], $notedSales, true)) {
                    $inst['pending_rep_amount'] = 0.0;
                }
                $notedSales[] = $inst['sale_id'];

                return $inst;
            })
            ->all();
    }

    /**
     * المؤشرات المختصرة أعلى التقرير: عدد الأقساط لكل فئة، وتركّز المديونية، وأقدم متأخر، وتحصيلات المناديب المعلقة
     *
     * @param  array<string, mixed>  $report
     * @param  array<int, array<string, mixed>>  $dueInstallments
     * @return array<string, mixed>
     */
    protected function buildHighlights(array $report, array $dueInstallments): array
    {
        $customers    = collect($report['customers']);
        $installments = $customers->flatMap(fn (array $customer) => $customer['installments']);
        $due          = collect($dueInstallments);
        $total        = (float) $report['totals']['total_scheduled_debt'];
        $overdueCount = $due->where('days_until_due', '<', 0)->count();

        return [
            'overdue_count'       => $overdueCount,
            'week_count'          => $due->count() - $overdueCount,
            'future_count'        => $installments->count() - $due->count(),
            'installments_count'  => $installments->count(),
            'due_customers_count' => $customers
                ->filter(fn (array $c) => $c['overdue_amount'] + $c['due_today_amount'] + $c['due_this_week_amount'] > 0)
                ->count(),
            'top_five_share'      => $customers->count() > 5 && $total > 0
                ? (int) round($customers->sortByDesc('total_scheduled_debt')->take(5)->sum('total_scheduled_debt') / $total * 100)
                : null,
            'oldest_overdue'      => $overdueCount > 0 ? $due->first() : null,
            'pending_rep_amount'  => round((float) $installments->unique('sale_id')->sum('pending_rep_collection_amount'), 2),
        ];
    }
}
