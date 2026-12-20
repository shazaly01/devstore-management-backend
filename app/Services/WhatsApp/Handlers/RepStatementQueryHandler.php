<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\User;
use App\Services\SalesRepresentativeStatementService;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class RepStatementQueryHandler implements QueryHandlerInterface
{
    protected SalesRepresentativeStatementService $statementService;
    protected WhatsAppUserResolverService $userResolver;

    public function __construct(
        ?SalesRepresentativeStatementService $statementService = null,
        ?WhatsAppUserResolverService $userResolver = null
    ) {
        $this->statementService = $statementService ?? app(SalesRepresentativeStatementService::class);
        $this->userResolver = $userResolver ?? app(WhatsAppUserResolverService::class);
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
            return "ℹ️ *نظام مناديب المبيعات غير مفعّل حالياً في إعدادات النظام.*\n"
                . 'يمكن للإدارة تفعيله من شاشة الإعدادات (قسم المبيعات).';
        }

        /** @var User|null $user */
        $user = $parsedIntent['user'] ?? null;
        $repName = trim((string) ($parsedIntent['rep_name'] ?? ''));
        $section = strtolower(trim((string) ($parsedIntent['rep_section'] ?? 'commissions')));
        $currency = config('app.currency', 'SDG');
        $dateRange = $this->resolveDateRange($parsedIntent);

        try {
            $resolved = $this->resolveTargetRepresentative($user, $repName);

            if ($resolved['error'] !== null) {
                return $resolved['error'];
            }

            if ($resolved['show_all_summary']) {
                return $this->formatAllRepresentativesReport($dateRange, $currency);
            }

            /** @var SalesRepresentative $rep */
            $rep = $resolved['rep'];

            $statement = $this->statementService->buildStatement(
                $rep,
                $dateRange['from'],
                $dateRange['to']
            );

            if ($section === 'statement') {
                return $this->formatDetailedStatement($rep, $statement, $dateRange, $currency, $resolved['alternatives']);
            }

            return $this->formatCommissionsAndDues($rep, $statement, $dateRange, $currency, $resolved['alternatives']);
        } catch (Throwable $e) {
            Log::error('RepStatementQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج كشف حساب ومستحقات المندوب حالياً، يرجى المحاولة لاحقاً.';
        }
    }

    /**
     * تحديد المندوب المستهدف مع فرض العزل الصارم للمندوب المقيّد بملفه فقط.
     *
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
                        'error'            => "❌ لم يتم العثور على أي مندوب مبيعات يطابق: \"{$repName}\".",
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
            'error'            => '⚠️ حسابك غير مربوط بملف مندوب مبيعات بعد. يرجى مراجعة الإدارة لربط حسابك بالمندوب في شاشة المستخدمين.',
        ];
    }

    /**
     * تقرير النسب والعمولات والمستحقات للمندوب
     *
     * @param  array<string, mixed>  $statement
     * @param  array{from: ?Carbon, to: ?Carbon, title: string}  $dateRange
     * @param  array<int, string>  $alternatives
     */
    protected function formatCommissionsAndDues(
        SalesRepresentative $rep,
        array $statement,
        array $dateRange,
        string $currency,
        array $alternatives = []
    ): string {
        $summary = $statement['summary'];
        $salesRate = $this->formatRate((float) ($rep->sales_commission_rate ?? 0));
        $collectionRate = $this->formatRate((float) ($rep->commission_rate ?? 0));

        $output = "💼 *ملخص النسب والمستحقات* — *{$rep->name}* (`{$rep->code}`)\n";
        if (!empty($rep->territory)) {
            $output .= "📍 *المنطقة*: {$rep->territory}\n";
        }
        $output .= "📅 *الفترة*: {$dateRange['title']}\n";
        if (!$rep->is_active) {
            $output .= "⚠️ _تنبيه: ملف هذا المندوب موقوف حالياً._\n";
        }
        if (!empty($alternatives)) {
            $output .= '↳ مشابه: ' . implode('، ', $alternatives) . "\n";
        }

        $output .= "-----------------------------------\n";
        $output .= "📐 *نسب العمولة المعتمدة*:\n";
        $output .= "├ عمولة البيع (إصدار الفواتير): *{$salesRate}%*\n";
        $output .= "└ عمولة التحصيل: *{$collectionRate}%*\n";
        $output .= "-----------------------------------\n";

        $output .= "📊 *أداء وعمولات الفترة*:\n";
        $output .= '├ صافي المبيعات: *' . number_format((float) $summary['net_sales'], 0) . " {$currency}* ({$summary['sales_invoices_count']} فاتورة)\n";
        if ((float) $summary['total_returns_amount'] > 0) {
            $output .= '├ المرتجعات: ' . number_format((float) $summary['total_returns_amount'], 0) . " {$currency} ({$summary['returns_invoices_count']})\n";
        }
        $output .= '├ إجمالي التحصيلات: *' . number_format((float) $summary['total_collected_amount'], 0) . " {$currency}*\n";
        $output .= '├ عمولة البيع المكتسبة: *' . number_format((float) $summary['earned_sales_commission'], 0) . " {$currency}*\n";
        $output .= '├ عمولة التحصيل المكتسبة: *' . number_format((float) $summary['earned_collection_commission'], 0) . " {$currency}*\n";
        $output .= '├ إجمالي العمولات المكتسبة: *' . number_format((float) $summary['earned_commission'], 0) . " {$currency}*\n";
        $output .= '└ المصروف / السلف خلال الفترة: *' . number_format((float) $summary['net_paid_out'], 0) . " {$currency}*\n";
        $output .= "-----------------------------------\n";
        $output .= $this->formatBalanceFooter((float) $summary['current_balance'], $currency);
        $output .= "\n💡 _لتفاصيل آخر الحركات أرسل: `كشف حسابي` | وللفترة السابقة: `عمولاتي الشهر الماضي`_";

        return trim($output);
    }

    /**
     * كشف الحساب المختصر للمندوب (ملخص الرصيد + آخر 10 حركات مالية)
     *
     * @param  array<string, mixed>  $statement
     * @param  array{from: ?Carbon, to: ?Carbon, title: string}  $dateRange
     * @param  array<int, string>  $alternatives
     */
    protected function formatDetailedStatement(
        SalesRepresentative $rep,
        array $statement,
        array $dateRange,
        string $currency,
        array $alternatives = []
    ): string {
        $summary = $statement['summary'];
        $timeline = $statement['timeline'];

        $output = "📑 *كشف حساب المندوب* — *{$rep->name}* (`{$rep->code}`)\n";
        $output .= "📅 *الفترة*: {$dateRange['title']}\n";
        if (!$rep->is_active) {
            $output .= "⚠️ _تنبيه: ملف هذا المندوب موقوف حالياً._\n";
        }
        if (!empty($alternatives)) {
            $output .= '↳ مشابه: ' . implode('، ', $alternatives) . "\n";
        }

        $output .= "-----------------------------------\n";
        $output .= '├ العمولات المكتسبة: *+' . number_format((float) $summary['earned_commission'], 0) . " {$currency}*\n";
        $output .= '├ المصروف والسلف (صافي): *-' . number_format((float) $summary['net_paid_out'], 0) . " {$currency}*\n";
        $output .= $this->formatBalanceFooter((float) $summary['current_balance'], $currency);
        $output .= "\n-----------------------------------\n";

        if ($timeline->isEmpty()) {
            $output .= "ℹ️ لا توجد حركات عمولات أو سدادات مسجلة في هذه الفترة.\n";
            $output .= '💡 _جرب: `كشف حسابي الشامل` أو `عمولاتي الشهر الماضي`_';

            return trim($output);
        }

        $visible = $timeline->take(10);
        $output .= "🧾 *آخر الحركات* (الأحدث أولاً):\n";

        foreach ($visible as $entry) {
            $shortDate = strlen((string) $entry['date']) >= 10
                ? substr((string) $entry['date'], 5, 5)
                : (string) $entry['date'];
            $delta = (float) $entry['delta'];
            $sign = $delta >= 0 ? '+' : '-';
            $icon = $delta >= 0 ? '🟢' : '🔴';
            $ref = !empty($entry['reference']) ? " #{$entry['reference']}" : '';
            $party = !empty($entry['party']) && $entry['party'] !== '-' ? " ({$entry['party']})" : '';

            $output .= "• {$shortDate} | {$entry['label']}{$ref}{$party}\n";
            $output .= "   └ {$icon} *{$sign}" . number_format(abs($delta), 0) . " {$currency}*\n";
        }

        $remaining = $timeline->count() - $visible->count();
        if ($remaining > 0) {
            $output .= "\n💡 _توجد *{$remaining}* حركات أقدم ضمن هذه الفترة مسجلة في النظام._";
        }

        return trim($output);
    }

    /**
     * تقرير المدير الشامل لأداء ومستحقات جميع المناديب النشطين
     *
     * @param  array{from: ?Carbon, to: ?Carbon, title: string}  $dateRange
     */
    protected function formatAllRepresentativesReport(array $dateRange, string $currency): string
    {
        $rows = $this->statementService->buildAllRepresentativesSummary($dateRange['from'], $dateRange['to']);

        if ($rows->isEmpty()) {
            return 'ℹ️ لا يوجد مناديب مبيعات نشطون مسجلون في النظام حالياً.';
        }

        $output = "💼 *تقرير أداء ومستحقات المناديب*\n";
        $output .= "📅 *الفترة*: {$dateRange['title']}\n";
        $output .= "-----------------------------------\n";

        $totalSales = 0.0;
        $totalCollections = 0.0;
        $totalEarned = 0.0;
        $totalBalance = 0.0;

        foreach ($rows->take(12) as $index => $row) {
            $num = $index + 1;
            $totalSales += (float) $row['net_sales'];
            $totalCollections += (float) $row['net_collections'];
            $totalEarned += (float) $row['earned_commission'];
            $totalBalance += (float) $row['current_balance'];

            $bal = (float) $row['current_balance'];
            $balIcon = $bal > 0.01 ? '🟢' : ($bal < -0.01 ? '🔴' : '⚪');
            $balLabel = $bal > 0.01
                ? 'مستحق له: ' . number_format($bal, 0)
                : ($bal < -0.01 ? 'عليه سلفة: ' . number_format(abs($bal), 0) : 'خالص (0)');

            $output .= "{$num}. *{$row['name']}* (`{$row['code']}`)\n";
            $output .= '   ├ مبيعات: ' . number_format((float) $row['net_sales'], 0) . ' · تحصيل: ' . number_format((float) $row['net_collections'], 0) . "\n";
            $output .= '   └ عمولة الفترة: *' . number_format((float) $row['earned_commission'], 0) . "* · {$balIcon} {$balLabel} {$currency}\n";
        }

        $output .= "-----------------------------------\n";
        $output .= '📊 *إجمالي المبيعات*: ' . number_format($totalSales, 0) . " {$currency}\n";
        $output .= '💵 *إجمالي التحصيلات*: ' . number_format($totalCollections, 0) . " {$currency}\n";
        $output .= '💰 *إجمالي العمولات*: *' . number_format($totalEarned, 0) . " {$currency}*\n";
        $output .= '📌 *صافي أرصدة المناديب*: *' . number_format($totalBalance, 0) . " {$currency}*\n";
        $output .= '💡 _لتفاصيل مندوب معين أرسل: `كشف حساب المندوب [الاسم]`_';

        return trim($output);
    }

    /**
     * تحديد النطاق الزمني (الافتراضي: الشهر الحالي، مع دعم الفترات الشائعة أو الكل)
     *
     * @return array{from: ?Carbon, to: ?Carbon, title: string}
     */
    protected function resolveDateRange(array $parsedIntent): array
    {
        $period = strtolower(trim((string) ($parsedIntent['period'] ?? '')));
        $rawDate = trim((string) ($parsedIntent['date'] ?? ''));

        if ($period === 'all') {
            return [
                'from'  => null,
                'to'    => null,
                'title' => 'كامل السجل (الشامل)',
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
                'title' => 'الأسبوع الحالي (من ' . $start->format('m/d') . ' إلى ' . now()->format('m/d') . ')',
            ];
        }

        if ($period === 'last_week') {
            $start = now()->subWeek()->startOfWeek();
            $end = now()->subWeek()->endOfWeek();

            return [
                'from'  => $start->copy()->startOfDay(),
                'to'    => $end->copy()->endOfDay(),
                'title' => 'الأسبوع الماضي (من ' . $start->format('m/d') . ' إلى ' . $end->format('m/d') . ')',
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
                // العودة للافتراضي (الشهر الحالي) عند تعذر قراءة التاريخ
            }
        }

        return [
            'from'  => now()->startOfMonth()->startOfDay(),
            'to'    => now()->endOfDay(),
            'title' => 'الشهر الحالي (' . now()->locale('ar')->isoFormat('MMMM YYYY') . ')',
        ];
    }

    protected function formatBalanceFooter(float $balance, string $currency): string
    {
        if ($balance > 0.01) {
            return '🟢 *الرصيد الحالي الصافي (مستحق لك على الشركة)*: *' . number_format($balance, 0) . " {$currency}*";
        }

        if ($balance < -0.01) {
            return '🔴 *الرصيد الحالي الصافي (عليه سلفة/عهدة للشركة)*: *' . number_format(abs($balance), 0) . " {$currency}*";
        }

        return '⚪ *الرصيد الحالي الصافي*: *0 ' . $currency . '* (حساب متوازن / خالص)';
    }

    protected function formatRate(float $rate): string
    {
        return fmod($rate, 1.0) == 0.0
            ? (string) (int) $rate
            : rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
    }
}
