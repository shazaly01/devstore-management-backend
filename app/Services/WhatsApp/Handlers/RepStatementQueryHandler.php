<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\User;
use App\Services\SalesRepresentativeStatementService;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class RepStatementQueryHandler implements QueryHandlerInterface
{
    protected SalesRepresentativeStatementService $statementService;
    protected WhatsAppUserResolverService $userResolver;
    protected WhatsAppMessageFormatter $fmt;

    public function __construct(
        ?SalesRepresentativeStatementService $statementService = null,
        ?WhatsAppUserResolverService $userResolver = null,
        ?WhatsAppMessageFormatter $fmt = null
    ) {
        $this->statementService = $statementService ?? app(SalesRepresentativeStatementService::class);
        $this->userResolver     = $userResolver ?? app(WhatsAppUserResolverService::class);
        $this->fmt              = $fmt ?? app(WhatsAppMessageFormatter::class);
    }

    public function getIntentName(): string
    {
        return 'rep_statement';
    }

    public function getDescription(): string
    {
        return 'استعلام المندوب عن نسب عمولاته ومستحقاته وكشف حسابه المختصر، أو استعلام المدير عن أداء ومستحقات المناديب.';
    }

    public function handle(array $parsedIntent): string
    {
        if (!(bool) Setting::get('sales_enable_representatives', false)) {
            return 'ℹ️ نظام مناديب المبيعات غير مفعّل حالياً في إعدادات النظام.';
        }

        /** @var User|null $user */
        $user      = $parsedIntent['user'] ?? null;
        $repName   = trim((string) ($parsedIntent['rep_name'] ?? ''));
        $section   = strtolower(trim((string) ($parsedIntent['rep_section'] ?? 'commissions')));
        $dateRange = $this->resolveDateRange($parsedIntent);

        try {
            $resolved = $this->resolveTargetRepresentative($user, $repName);

            if ($resolved['error'] !== null) {
                return $resolved['error'];
            }

            if ($resolved['show_all_summary']) {
                return $this->formatAllRepresentativesReport($dateRange);
            }

            /** @var SalesRepresentative $rep */
            $rep = $resolved['rep'];

            $statement = $this->statementService->buildStatement(
                $rep,
                $dateRange['from'],
                $dateRange['to']
            );

            if ($section === 'statement') {
                return $this->formatDetailedStatement($rep, $statement, $dateRange, $resolved['alternatives']);
            }

            return $this->formatCommissionsAndDues($rep, $statement, $dateRange, $resolved['alternatives']);
        } catch (Throwable $e) {
            Log::error('RepStatementQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج كشف حساب ومستحقات المندوب حالياً، يرجى المحاولة لاحقاً.';
        }
    }

    /**
     * @return array{rep: ?SalesRepresentative, show_all_summary: bool, alternatives: array<int, string>, error: ?string}
     */
    protected function resolveTargetRepresentative(?User $user, string $repName): array
    {
        if ($this->userResolver->isRestrictedToOwnRepresentative($user)) {
            $ownRep = $user->salesRepresentative ?: SalesRepresentative::find($user->sales_representative_id);
            if (!$ownRep) {
                return [
                    'rep'              => null,
                    'show_all_summary' => false,
                    'alternatives'     => [],
                    'error'            => '⚠️ ملف المندوب المرتبط بحسابك غير موجود أو محذوف. يرجى مراجعة الإدارة.',
                ];
            }

            return [
                'rep'              => $ownRep,
                'show_all_summary' => false,
                'alternatives'     => [],
                'error'            => null,
            ];
        }

        if ($this->userResolver->canManageAllRepresentatives($user)) {
            if ($repName !== '') {
                $found = $this->statementService->findRepresentative($repName);
                if (!$found['match']) {
                    return [
                        'rep'              => null,
                        'show_all_summary' => false,
                        'alternatives'     => [],
                        'error'            => '❌ لم يُعثر على مندوب يطابق: ' . $this->fmt->bold($repName),
                    ];
                }

                return [
                    'rep'              => $found['match'],
                    'show_all_summary' => false,
                    'alternatives'     => $found['alternatives'],
                    'error'            => null,
                ];
            }

            if ($user !== null && !empty($user->sales_representative_id)) {
                $ownRep = $user->salesRepresentative ?: SalesRepresentative::find($user->sales_representative_id);
                if ($ownRep) {
                    return [
                        'rep'              => $ownRep,
                        'show_all_summary' => false,
                        'alternatives'     => [],
                        'error'            => null,
                    ];
                }
            }

            return [
                'rep'              => null,
                'show_all_summary' => true,
                'alternatives'     => [],
                'error'            => null,
            ];
        }

        return [
            'rep'              => null,
            'show_all_summary' => false,
            'alternatives'     => [],
            'error'            => '⚠️ حسابك غير مربوط بملف مندوب مبيعات بعد. يرجى مراجعة الإدارة.',
        ];
    }

    /**
     * @param  array<string, mixed>  $statement
     * @param  array{from: ?Carbon, to: ?Carbon, title: string}  $dateRange
     * @param  array<int, string>  $alternatives
     */
    protected function formatCommissionsAndDues(
        SalesRepresentative $rep,
        array $statement,
        array $dateRange,
        array $alternatives = []
    ): string {
        $summary        = $statement['summary'];
        $salesRate      = $this->fmt->percent((float) ($rep->sales_commission_rate ?? 0), 2);
        $collectionRate = $this->fmt->percent((float) ($rep->commission_rate ?? 0), 2);

        $subtitleParts = [(string) $rep->name, (string) $rep->code];
        if (!empty($rep->territory)) {
            $subtitleParts[] = (string) $rep->territory;
        }

        $headerLines = [
            $this->fmt->header('💼', 'النسب والمستحقات', implode(' · ', $subtitleParts)),
            "الفترة: {$dateRange['title']}",
        ];
        if (!$rep->is_active) {
            $headerLines[] = $this->fmt->italic('تنبيه: ملف هذا المندوب موقوف حالياً.');
        }
        if (!empty($alternatives)) {
            $headerLines[] = 'مشابه: ' . implode('، ', $alternatives);
        }

        $ratesLines = [
            $this->fmt->bold('نسب العمولة:'),
            "البيع: {$salesRate} · التحصيل: {$collectionRate}",
        ];

        $perfLines = [
            $this->fmt->bold('أداء الفترة:'),
            'صافي المبيعات: ' . $this->fmt->money((float) $summary['net_sales']) . " ({$summary['sales_invoices_count']})",
        ];
        if ((float) $summary['total_returns_amount'] > 0) {
            $perfLines[] = 'المرتجعات: ' . $this->fmt->money((float) $summary['total_returns_amount']) . " ({$summary['returns_invoices_count']})";
        }
        $perfLines[] = 'التحصيلات: ' . $this->fmt->money((float) $summary['total_collected_amount']);
        $perfLines[] = 'عمولة البيع: ' . $this->fmt->money((float) $summary['earned_sales_commission']);
        $perfLines[] = 'عمولة التحصيل: ' . $this->fmt->money((float) $summary['earned_collection_commission']);
        $perfLines[] = 'إجمالي العمولات: ' . $this->fmt->bold($this->fmt->money((float) $summary['earned_commission']));
        $perfLines[] = 'المصروف/السلف: ' . $this->fmt->money((float) $summary['net_paid_out']);

        return $this->fmt->card([
            implode("\n", $headerLines),
            implode("\n", $ratesLines),
            implode("\n", $perfLines),
            $this->formatBalanceFooter((float) $summary['current_balance']),
            'للحركات: ' . $this->fmt->code('كشف حسابي') . "\nللشهر الماضي: " . $this->fmt->code('عمولاتي الشهر الماضي'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $statement
     * @param  array{from: ?Carbon, to: ?Carbon, title: string}  $dateRange
     * @param  array<int, string>  $alternatives
     */
    protected function formatDetailedStatement(
        SalesRepresentative $rep,
        array $statement,
        array $dateRange,
        array $alternatives = []
    ): string {
        $summary  = $statement['summary'];
        $timeline = $statement['timeline'];

        $headerLines = [
            $this->fmt->header('📑', 'كشف حساب المندوب', "{$rep->name} · {$rep->code}"),
            "الفترة: {$dateRange['title']}",
        ];
        if (!$rep->is_active) {
            $headerLines[] = $this->fmt->italic('تنبيه: ملف هذا المندوب موقوف حالياً.');
        }
        if (!empty($alternatives)) {
            $headerLines[] = 'مشابه: ' . implode('، ', $alternatives);
        }

        $summaryLines = [
            'العمولات (له): ' . $this->fmt->money((float) $summary['earned_commission']),
            'المصروف/السلف (عليه): ' . $this->fmt->money((float) $summary['net_paid_out']),
            $this->formatBalanceFooter((float) $summary['current_balance']),
        ];

        if ($timeline->isEmpty()) {
            return $this->fmt->joinSections([
                implode("\n", $headerLines),
                implode("\n", $summaryLines),
                'ℹ️ لا توجد حركات مسجلة في هذه الفترة.',
                'جرّب: ' . $this->fmt->code('كشف حسابي الشامل') . ' أو ' . $this->fmt->code('عمولاتي الشهر الماضي'),
            ]);
        }

        $visible   = $timeline->take(10);
        $moveCards = [];

        foreach ($visible as $idx => $entry) {
            $shortDate = strlen((string) $entry['date']) >= 10
                ? substr((string) $entry['date'], 5, 5)
                : (string) $entry['date'];
            $delta     = (float) $entry['delta'];
            $icon      = $delta >= 0 ? '🟢' : '🔴';
            $dirLabel  = $delta >= 0 ? 'له' : 'عليه';
            $ref       = !empty($entry['reference']) ? ' · ' . $this->fmt->code((string) $entry['reference']) : '';
            $party     = !empty($entry['party']) && $entry['party'] !== '-' ? " · {$entry['party']}" : '';

            $moveCards[] = $this->fmt->numbered($idx + 1, "{$entry['label']}", [
                "{$icon} {$dirLabel}: " . $this->fmt->bold($this->fmt->money(abs($delta))),
                "{$shortDate}{$ref}{$party}",
            ]);
        }

        $remaining = $timeline->count() - $visible->count();
        $footer    = $remaining > 0
            ? $this->fmt->italic("توجد {$remaining} حركات أقدم ضمن هذه الفترة في النظام.")
            : null;

        return $this->fmt->card([
            implode("\n", $headerLines),
            implode("\n", $summaryLines),
            $this->fmt->itemList($moveCards),
            $footer,
        ]);
    }

    /**
     * @param  array{from: ?Carbon, to: ?Carbon, title: string}  $dateRange
     */
    protected function formatAllRepresentativesReport(array $dateRange): string
    {
        $rows = $this->statementService->buildAllRepresentativesSummary($dateRange['from'], $dateRange['to']);

        if ($rows->isEmpty()) {
            return 'ℹ️ لا يوجد مناديب مبيعات نشطون مسجلون حالياً.';
        }

        $blocks           = [];
        $totalSales       = 0.0;
        $totalCollections = 0.0;
        $totalEarned      = 0.0;
        $totalBalance     = 0.0;

        foreach ($rows->take(12) as $index => $row) {
            $totalSales       += (float) $row['net_sales'];
            $totalCollections += (float) $row['net_collections'];
            $totalEarned      += (float) $row['earned_commission'];
            $totalBalance     += (float) $row['current_balance'];

            $bal      = (float) $row['current_balance'];
            $balIcon  = $bal > 0.01 ? '🟢' : ($bal < -0.01 ? '🔴' : '⚪');
            $balLabel = $bal > 0.01
                ? 'مستحق له: ' . $this->fmt->money($bal)
                : ($bal < -0.01 ? 'عليه سلفة: ' . $this->fmt->money(abs($bal)) : 'خالص (0)');

            $blocks[] = $this->fmt->numbered($index + 1, "{$row['name']} ({$row['code']})", [
                'مبيعات: ' . $this->fmt->money((float) $row['net_sales']),
                'تحصيل: ' . $this->fmt->money((float) $row['net_collections']),
                'عمولة الفترة: ' . $this->fmt->bold($this->fmt->money((float) $row['earned_commission'])),
                "{$balIcon} {$balLabel}",
            ]);
        }

        $totals = implode("\n", [
            'إجمالي المبيعات: ' . $this->fmt->money($totalSales),
            'إجمالي التحصيلات: ' . $this->fmt->money($totalCollections),
            'إجمالي العمولات: ' . $this->fmt->bold($this->fmt->money($totalEarned)),
            'صافي الأرصدة: ' . $this->fmt->bold($this->fmt->money($totalBalance)),
        ]);

        return $this->fmt->card([
            $this->fmt->header('💼', 'أداء ومستحقات المناديب', $dateRange['title']),
            $this->fmt->itemList($blocks),
            $totals,
            'لتفاصيل مندوب: ' . $this->fmt->code('كشف حساب المندوب [الاسم]'),
        ]);
    }

    /**
     * @return array{from: ?Carbon, to: ?Carbon, title: string}
     */
    protected function resolveDateRange(array $parsedIntent): array
    {
        $period  = strtolower(trim((string) ($parsedIntent['period'] ?? '')));
        $rawDate = trim((string) ($parsedIntent['date'] ?? ''));

        if ($period === 'all') {
            return [
                'from'  => null,
                'to'    => null,
                'title' => 'كامل السجل',
            ];
        }

        if ($period === 'today') {
            return [
                'from'  => now()->startOfDay(),
                'to'    => now()->endOfDay(),
                'title' => 'اليوم (' . now()->format('Y/m/d') . ')',
            ];
        }

        if ($period === 'yesterday') {
            $yesterday = now()->subDay();

            return [
                'from'  => $yesterday->copy()->startOfDay(),
                'to'    => $yesterday->copy()->endOfDay(),
                'title' => 'أمس (' . $yesterday->format('Y/m/d') . ')',
            ];
        }

        if ($period === 'this_week') {
            $start = now()->startOfWeek();

            return [
                'from'  => $start->copy()->startOfDay(),
                'to'    => now()->endOfDay(),
                'title' => 'الأسبوع الحالي (' . $start->format('m/d') . ' - ' . now()->format('m/d') . ')',
            ];
        }

        if ($period === 'last_week') {
            $start = now()->subWeek()->startOfWeek();
            $end   = now()->subWeek()->endOfWeek();

            return [
                'from'  => $start->copy()->startOfDay(),
                'to'    => $end->copy()->endOfDay(),
                'title' => 'الأسبوع الماضي (' . $start->format('m/d') . ' - ' . $end->format('m/d') . ')',
            ];
        }

        if ($period === 'last_month') {
            $lastMonth = now()->subMonth();

            return [
                'from'  => $lastMonth->copy()->startOfMonth()->startOfDay(),
                'to'    => $lastMonth->copy()->endOfMonth()->endOfDay(),
                'title' => 'الشهر الماضي (' . $lastMonth->locale('ar')->isoFormat('MMMM YYYY') . ')',
            ];
        }

        if ($rawDate !== '') {
            try {
                $target = Carbon::parse($rawDate);

                return [
                    'from'  => $target->copy()->startOfDay(),
                    'to'    => $target->copy()->endOfDay(),
                    'title' => $target->format('Y/m/d'),
                ];
            } catch (Throwable) {
                // العودة للشهر الحالي عند تعذر قراءة التاريخ
            }
        }

        return [
            'from'  => now()->startOfMonth()->startOfDay(),
            'to'    => now()->endOfDay(),
            'title' => 'الشهر الحالي (' . now()->locale('ar')->isoFormat('MMMM YYYY') . ')',
        ];
    }

    protected function formatBalanceFooter(float $balance): string
    {
        if ($balance > 0.01) {
            return '🟢 الصافي (مستحق لك): ' . $this->fmt->bold($this->fmt->money($balance));
        }

        if ($balance < -0.01) {
            return '🔴 الصافي (عليه سلفة): ' . $this->fmt->bold($this->fmt->money(abs($balance)));
        }

        return '⚪ الصافي: ' . $this->fmt->bold($this->fmt->money(0)) . ' (خالص)';
    }
}
