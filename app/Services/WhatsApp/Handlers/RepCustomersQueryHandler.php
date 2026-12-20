<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Customer;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\User;
use App\Services\SalesRepresentativeStatementService;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use Illuminate\Support\Facades\Log;
use Throwable;

class RepCustomersQueryHandler implements QueryHandlerInterface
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
        return 'rep_customers';
    }

    public function getDescription(): string
    {
        return 'استعلام المندوب عن صيدلياته/عملائه المسندين له ومديونياتهم وحدود الائتمان، أو استعلام المدير عن صيدليات مندوب معين.';
    }

    public function handle(array $parsedIntent): string
    {
        if (!(bool) Setting::get('sales_enable_representatives', false)) {
            return 'ℹ️ نظام مناديب المبيعات غير مفعّل حالياً في إعدادات النظام.';
        }

        /** @var User|null $user */
        $user           = $parsedIntent['user'] ?? null;
        $repName        = trim((string) ($parsedIntent['rep_name'] ?? ''));
        $customerSearch = trim((string) ($parsedIntent['party_name'] ?? $parsedIntent['customer_name'] ?? ''));

        try {
            $resolved = $this->resolveTargetRepresentative($user, $repName);

            if ($resolved['error'] !== null) {
                return $resolved['error'];
            }

            if ($resolved['show_all_summary']) {
                return $this->formatAllRepsCustomersOverview();
            }

            /** @var SalesRepresentative $rep */
            $rep = $resolved['rep'];

            if ($customerSearch !== '') {
                return $this->handleSingleCustomerForRep($rep, $customerSearch);
            }

            return $this->formatRepCustomersList($rep, $resolved['alternatives']);
        } catch (Throwable $e) {
            Log::error('RepCustomersQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج تقرير صيدليات المندوب حالياً، يرجى المحاولة لاحقاً.';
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

    protected function handleSingleCustomerForRep(SalesRepresentative $rep, string $search): string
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
            return "⚠️ لم يُعثر على صيدلية مسندة للمندوب {$rep->name} تطابق: " . $this->fmt->bold($search);
        }

        $customerCards = [];

        foreach ($customers as $customer) {
            /** @var Customer $customer */
            $balance     = round((float) $customer->current_balance, 2);
            $creditLimit = round((float) ($customer->credit_limit ?? 0), 2);
            $status      = $this->getCustomerBalanceStatus($balance);

            $lines = ['▫️ ' . $this->fmt->bold((string) $customer->name)];
            if (!empty($customer->phone)) {
                $lines[] = "📞 {$customer->phone}";
            }
            $lines[] = 'الرصيد: ' . $this->fmt->bold($this->fmt->money(abs($balance)));
            $lines[] = "الحالة: {$status}";

            if ($creditLimit > 0) {
                $overNote = $balance > $creditLimit ? ' · متجاوز للحد ⚠️' : '';
                $lines[]  = 'حد الائتمان: ' . $this->fmt->money($creditLimit) . $overNote;
            }

            $customerCards[] = implode("\n", $lines);
        }

        return $this->fmt->card([
            $this->fmt->header('🏥', 'مديونية صيدلية', "مندوب: {$rep->name}"),
            $this->fmt->itemList($customerCards),
        ]);
    }

    /**
     * @param  array<int, string>  $alternatives
     */
    protected function formatRepCustomersList(SalesRepresentative $rep, array $alternatives = []): string
    {
        $customers = Customer::query()
            ->where('sales_representative_id', $rep->id)
            ->select(['id', 'name', 'phone', 'credit_limit', 'current_balance'])
            ->orderByDesc('current_balance')
            ->orderBy('name')
            ->get();

        $subtitleParts = [(string) $rep->name, (string) $rep->code];
        if (!empty($rep->territory)) {
            $subtitleParts[] = (string) $rep->territory;
        }
        $headerLines = [$this->fmt->header('🏥', 'صيدليات المندوب', implode(' · ', $subtitleParts))];
        if (!$rep->is_active) {
            $headerLines[] = $this->fmt->italic('تنبيه: ملف هذا المندوب موقوف حالياً.');
        }
        if (!empty($alternatives)) {
            $headerLines[] = 'مشابه: ' . implode('، ', $alternatives);
        }

        if ($customers->isEmpty()) {
            return $this->fmt->joinSections([
                implode("\n", $headerLines),
                'ℹ️ لا توجد صيدليات أو عملاء مسندون لهذا المندوب حالياً.',
            ]);
        }

        $totalCount     = $customers->count();
        $debtors        = $customers->filter(fn (Customer $c): bool => (float) $c->current_balance > 0.01)->values();
        $debtorsCount   = $debtors->count();
        $totalDebt      = round((float) $debtors->sum('current_balance'), 2);
        $overLimitCount = $debtors->filter(fn (Customer $c): bool => (float) ($c->credit_limit ?? 0) > 0 && (float) $c->current_balance > (float) $c->credit_limit)->count();

        $summaryLines = [
            "الصيدليات: {$totalCount} (مدين: {$debtorsCount})",
            'المديونيات: ' . $this->fmt->bold($this->fmt->money($totalDebt)),
        ];
        if ($overLimitCount > 0) {
            $summaryLines[] = "متجاوزو الائتمان: {$overLimitCount} ⚠️";
        }

        $listPool = $debtors->isNotEmpty() ? $debtors : $customers;
        $visible  = $listPool->take(15);
        $blocks   = [];

        if ($debtors->isEmpty()) {
            $blocks[] = '✅ لا توجد مديونيات قائمة على صيدلياتك حالياً.';
        }

        foreach ($visible as $index => $customer) {
            /** @var Customer $customer */
            $balance     = round((float) $customer->current_balance, 2);
            $creditLimit = round((float) ($customer->credit_limit ?? 0), 2);

            $icon        = $balance > 0.01 ? '🔴' : ($balance < -0.01 ? '🟢' : '⚪');
            $balanceText = $balance > 0.01
                ? $this->fmt->bold($this->fmt->money($balance))
                : ($balance < -0.01 ? 'دائن: ' . $this->fmt->money(abs($balance)) : 'خالص (0)');

            $details = ["{$icon} {$balanceText}"];
            if (!empty($customer->phone)) {
                $details[] = "📞 {$customer->phone}";
            }
            if ($creditLimit > 0 && $balance > $creditLimit) {
                $details[] = 'تجاوز الحد (' . $this->fmt->money($creditLimit, false) . ') ⚠️';
            }

            $blocks[] = $this->fmt->numbered($index + 1, (string) $customer->name, $details);
        }

        $footer        = null;
        $hiddenDebtors = $debtors->count() > 15 ? $debtors->count() - 15 : 0;
        if ($hiddenDebtors > 0) {
            $hiddenDebtSum = round((float) $debtors->slice(15)->sum('current_balance'), 2);
            $footer        = "يوجد {$hiddenDebtors} صيدليات مدينة أخرى بإجمالي " . $this->fmt->money($hiddenDebtSum);
        } elseif ($debtors->isNotEmpty() && $totalCount > $debtorsCount) {
            $clearCount = $totalCount - $debtorsCount;
            $footer     = $this->fmt->italic("يوجد {$clearCount} صيدليات أخرى حسابها خالص.");
        }

        return $this->fmt->card([
            implode("\n", $headerLines),
            implode("\n", $summaryLines),
            $this->fmt->itemList($blocks),
            $footer,
        ]);
    }

    protected function formatAllRepsCustomersOverview(): string
    {
        $summaryRows = $this->statementService->buildAllRepresentativesSummary();

        if ($summaryRows->isEmpty()) {
            return 'ℹ️ لا يوجد مناديب مبيعات نشطون مسجلون حالياً.';
        }

        $blocks         = [];
        $grandCustomers = 0;
        $grandDebt      = 0.0;

        foreach ($summaryRows->sortByDesc('customers_debt')->values() as $index => $row) {
            $grandCustomers += (int) $row['customers_count'];
            $grandDebt      += (float) $row['customers_debt'];
            $title           = (string) $row['name'] . (!empty($row['territory']) ? " ({$row['territory']})" : '');

            $blocks[] = $this->fmt->numbered($index + 1, $title, [
                "صيدليات: {$row['customers_count']}",
                'مديونيات: ' . $this->fmt->bold($this->fmt->money((float) $row['customers_debt'])),
            ]);
        }

        return $this->fmt->card([
            $this->fmt->header('🏥', 'مديونيات المناديب'),
            $this->fmt->itemList($blocks),
            "الإجمالي: {$grandCustomers} صيدلية · " . $this->fmt->bold($this->fmt->money($grandDebt)),
            'لتفاصيل مندوب: ' . $this->fmt->code('صيدليات المندوب [الاسم]'),
        ]);
    }

    protected function getCustomerBalanceStatus(float $balance): string
    {
        if ($balance > 0.01) {
            return 'مدين على الصيدلية 🔴';
        }
        if ($balance < -0.01) {
            return 'دائن للصيدلية 🟢';
        }

        return 'خالص (متوازن) ⚪';
    }

    protected function normalizeArabic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }
}
