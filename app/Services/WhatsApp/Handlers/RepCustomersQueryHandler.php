<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Customer;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\User;
use App\Services\SalesRepresentativeStatementService;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use Illuminate\Support\Facades\Log;
use Throwable;

class RepCustomersQueryHandler implements QueryHandlerInterface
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
        return 'rep_customers';
    }

    public function getDescription(): string
    {
        return 'استعلام المندوب عن صيدلياته/عملائه المسندين له ومديونياتهم وحدود الائتمان، أو استعلام المدير عن صيدليات مندوب معين.';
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
        $customerSearch = trim((string) ($parsedIntent['party_name'] ?? $parsedIntent['customer_name'] ?? ''));
        $currency = config('app.currency', 'SDG');

        try {
            $resolved = $this->resolveTargetRepresentative($user, $repName);

            if ($resolved['error'] !== null) {
                return $resolved['error'];
            }

            if ($resolved['show_all_summary']) {
                return $this->formatAllRepsCustomersOverview($currency);
            }

            /** @var SalesRepresentative $rep */
            $rep = $resolved['rep'];

            if ($customerSearch !== '') {
                return $this->handleSingleCustomerForRep($rep, $customerSearch, $currency);
            }

            return $this->formatRepCustomersList($rep, $currency, $resolved['alternatives']);
        } catch (Throwable $e) {
            Log::error('RepCustomersQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج تقرير صيدليات المندوب حالياً، يرجى المحاولة لاحقاً.';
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
     * البحث عن صيدلية/عميل محدد ضمن صيدليات المندوب فقط
     */
    protected function handleSingleCustomerForRep(SalesRepresentative $rep, string $search, string $currency): string
    {
        $normalized = $this->normalizeArabic($search);

        $customers = Customer::query()
            ->where('sales_representative_id', $rep->id)
            ->where(function ($q) use ($search, $normalized): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhereRaw(
                        "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                        ["%{$normalized}%"]
                    );
            })
            ->orderByDesc('current_balance')
            ->limit(5)
            ->get();

        if ($customers->isEmpty()) {
            return "⚠️ لم يتم العثور على أي صيدلية/عميل مسند للمندوب *{$rep->name}* يطابق: \"{$search}\".";
        }

        $output = "🏥 *استعلام مديونية صيدلية (مندوب: {$rep->name})*\n";
        $output .= "-----------------------------------\n";

        foreach ($customers as $customer) {
            /** @var Customer $customer */
            $balance = round((float) $customer->current_balance, 2);
            $creditLimit = round((float) ($customer->credit_limit ?? 0), 2);
            $status = $this->getCustomerBalanceStatus($balance);

            $output .= "🔹 *{$customer->name}*\n";
            if (!empty($customer->phone)) {
                $output .= "  ├ الهاتف: {$customer->phone}\n";
            }
            $output .= '  ├ الرصيد الحالي: *' . number_format(abs($balance), 0) . " {$currency}* ({$status})\n";

            if ($creditLimit > 0) {
                $overNote = $balance > $creditLimit ? ' ⚠️ *متجاوز للحد*' : '';
                $output .= '  └ حد الائتمان: ' . number_format($creditLimit, 0) . " {$currency}{$overNote}\n";
            }

            $output .= "\n";
        }

        return trim($output);
    }

    /**
     * عرض قائمة صيدليات المندوب ومديونياتها (أعلى 15 صيدلية مدينة مع إجمالي كامل الصيدليات)
     *
     * @param  array<int, string>  $alternatives
     */
    protected function formatRepCustomersList(SalesRepresentative $rep, string $currency, array $alternatives = []): string
    {
        $customers = Customer::query()
            ->where('sales_representative_id', $rep->id)
            ->select(['id', 'name', 'phone', 'credit_limit', 'current_balance'])
            ->orderByDesc('current_balance')
            ->orderBy('name')
            ->get();

        $header = "🏥 *صيدليات وعملاء المندوب*: *{$rep->name}* (`{$rep->code}`)\n";
        if (!empty($rep->territory)) {
            $header .= "📍 *المنطقة*: {$rep->territory}\n";
        }
        if (!$rep->is_active) {
            $header .= "⚠️ _تنبيه: ملف هذا المندوب موقوف حالياً._\n";
        }
        if (!empty($alternatives)) {
            $header .= '↳ مشابه: ' . implode('، ', $alternatives) . "\n";
        }

        if ($customers->isEmpty()) {
            return trim($header . "-----------------------------------\nℹ️ لا توجد أي صيدليات أو عملاء مسندون لهذا المندوب حالياً.");
        }

        $totalCount = $customers->count();
        $debtors = $customers->filter(fn (Customer $c): bool => (float) $c->current_balance > 0.01)->values();
        $debtorsCount = $debtors->count();
        $totalDebt = round((float) $debtors->sum('current_balance'), 2);
        $overLimitCount = $debtors->filter(fn (Customer $c): bool => (float) ($c->credit_limit ?? 0) > 0 && (float) $c->current_balance > (float) $c->credit_limit)->count();

        $output = $header;
        $output .= "-----------------------------------\n";
        $output .= "📊 *الملخص العام*:\n";
        $output .= "├ إجمالي الصيدليات: *{$totalCount}* (مدين: *{$debtorsCount}*)\n";
        $output .= '├ إجمالي المديونيات: *' . number_format($totalDebt, 0) . " {$currency}*\n";
        if ($overLimitCount > 0) {
            $output .= "└ ⚠️ متجاوزون لحد الائتمان: *{$overLimitCount}*\n";
        }
        $output .= "-----------------------------------\n";

        $listPool = $debtors->isNotEmpty() ? $debtors : $customers;
        $visible = $listPool->take(15);

        if ($debtors->isEmpty()) {
            $output .= "✅ *ممتاز!* لا توجد مديونيات قائمة على صيدلياتك حالياً.\n\n";
        }

        foreach ($visible as $index => $customer) {
            /** @var Customer $customer */
            $num = $index + 1;
            $balance = round((float) $customer->current_balance, 2);
            $creditLimit = round((float) ($customer->credit_limit ?? 0), 2);
            $phoneText = !empty($customer->phone) ? " · {$customer->phone}" : '';

            $icon = $balance > 0.01 ? '🔴' : ($balance < -0.01 ? '🟢' : '⚪');
            $balanceText = $balance > 0.01
                ? '*' . number_format($balance, 0) . " {$currency}*"
                : ($balance < -0.01 ? 'دائن: ' . number_format(abs($balance), 0) . " {$currency}" : 'خالص (0)');

            $limitBadge = ($creditLimit > 0 && $balance > $creditLimit)
                ? ' · ⚠️ تجاوز الحد (' . number_format($creditLimit, 0) . ')'
                : '';

            $output .= "{$num}. *{$customer->name}*{$phoneText}\n";
            $output .= "   └ {$icon} {$balanceText}{$limitBadge}\n";
        }

        $hiddenDebtors = $debtors->count() > 15 ? $debtors->count() - 15 : 0;
        if ($hiddenDebtors > 0) {
            $hiddenDebtSum = round((float) $debtors->slice(15)->sum('current_balance'), 2);
            $output .= "\n💡 _يوجد *{$hiddenDebtors}* صيدليات مدينة أخرى بإجمالي *" . number_format($hiddenDebtSum, 0) . " {$currency}*._";
        } elseif ($debtors->isNotEmpty() && $totalCount > $debtorsCount) {
            $clearCount = $totalCount - $debtorsCount;
            $output .= "\nℹ️ _يوجد *{$clearCount}* صيدليات أخرى حسابها خالص (0)._";
        }

        return trim($output);
    }

    /**
     * نظرة عامة للمدير على صيدليات ومديونيات كل المناديب عند عدم تحديد اسم مندوب
     */
    protected function formatAllRepsCustomersOverview(string $currency): string
    {
        $summaryRows = $this->statementService->buildAllRepresentativesSummary();

        if ($summaryRows->isEmpty()) {
            return 'ℹ️ لا يوجد مناديب مبيعات نشطون مسجلون في النظام حالياً.';
        }

        $output = "🏥 *ملخص الصيدليات والمديونيات حسب المناديب*\n";
        $output .= "-----------------------------------\n";

        $grandCustomers = 0;
        $grandDebt = 0.0;

        foreach ($summaryRows->sortByDesc('customers_debt')->values() as $index => $row) {
            $num = $index + 1;
            $grandCustomers += (int) $row['customers_count'];
            $grandDebt += (float) $row['customers_debt'];
            $territory = !empty($row['territory']) ? " ({$row['territory']})" : '';

            $output .= "{$num}. *{$row['name']}*{$territory}\n";
            $output .= "   └ صيدليات: *{$row['customers_count']}* · مديونيات: *" . number_format((float) $row['customers_debt'], 0) . " {$currency}*\n";
        }

        $output .= "-----------------------------------\n";
        $output .= "💰 *الإجمالي*: *{$grandCustomers}* صيدلية · *" . number_format($grandDebt, 0) . " {$currency}*\n";
        $output .= '💡 _لتفاصيل مندوب معين أرسل: `صيدليات المندوب [الاسم]`_';

        return trim($output);
    }

    protected function getCustomerBalanceStatus(float $balance): string
    {
        if ($balance > 0.01) {
            return 'مدين على الصيدلية 🔴';
        }
        if ($balance < -0.01) {
            return 'دائن للصيدلية 🟢';
        }

        return 'حساب متوازن ⚪';
    }

    protected function normalizeArabic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }
}
