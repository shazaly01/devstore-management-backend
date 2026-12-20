<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Customer;
use App\Models\Supplier;
use App\Models\User;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppCostCenterResolverService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use Illuminate\Support\Facades\Log;
use Throwable;

class PartyBalanceQueryHandler implements QueryHandlerInterface
{
    protected WhatsAppUserResolverService $userResolver;
    protected WhatsAppMessageFormatter $fmt;
    protected WhatsAppCostCenterResolverService $costCenters;

    public function __construct(
        ?WhatsAppUserResolverService $userResolver = null,
        ?WhatsAppMessageFormatter $fmt = null,
        ?WhatsAppCostCenterResolverService $costCenters = null
    ) {
        $this->userResolver = $userResolver ?? app(WhatsAppUserResolverService::class);
        $this->fmt          = $fmt ?? app(WhatsAppMessageFormatter::class);
        $this->costCenters  = $costCenters ?? app(WhatsAppCostCenterResolverService::class);
    }

    public function getIntentName(): string
    {
        return 'party_balance';
    }

    public function getDescription(): string
    {
        return 'الاستعلام عن رصيد حساب عميل أو مورد محدد بالاسم أو رقم الهاتف.';
    }

    public function handle(array $parsedIntent): string
    {
        $searchTerm = trim((string) (
            $parsedIntent['party_name']
            ?? $parsedIntent['customer_name']
            ?? $parsedIntent['supplier_name']
            ?? $parsedIntent['query']
            ?? $parsedIntent['search']
            ?? ''
        ));

        if ($searchTerm === '') {
            return "⚠️ يرجى تحديد اسم العميل أو المورد أو رقم هاتفه.\nمثال: " . $this->fmt->code('رصيد أحمد محمد');
        }

        /** @var User|null $user */
        $user      = $parsedIntent['user'] ?? null;
        $partyType = strtolower(trim((string) ($parsedIntent['party_type'] ?? 'all')));
        if (!in_array($partyType, ['customer', 'supplier', 'all'], true)) {
            $partyType = 'all';
        }

        $isRestrictedRep  = $this->userResolver->isRestrictedToOwnRepresentative($user);
        $canViewSuppliers = $this->userResolver->canViewSuppliers($user);

        if ($partyType === 'supplier' && !$canViewSuppliers) {
            return '⛔ عذراً، حسابك غير مخول للاستعلام عن أرصدة الموردين.';
        }

        $rawCenter = $parsedIntent['cost_center'] ?? $parsedIntent['branch'] ?? null;
        $resolved  = $this->costCenters->resolve(is_string($rawCenter) ? $rawCenter : null);
        if ($resolved['not_found'] && $resolved['query'] !== null) {
            return $this->costCenters->notFoundMessage($resolved['query']);
        }

        $scopedNote = $resolved['cost_center'] !== null
            ? $this->fmt->italic('ملاحظة: رصيد الحساب شامل لكل الشركة (غير مقسم بمركز تكلفة).')
            : null;

        $restrictedRepId = $isRestrictedRep ? (int) $user->sales_representative_id : null;
        $normalized      = $this->normalizeArabic($searchTerm);

        try {
            $customers = collect();
            $suppliers = collect();

            if ($partyType !== 'supplier') {
                $customers = Customer::query()
                    ->whereNull('deleted_at')
                    ->when($restrictedRepId !== null, fn ($q) => $q->where('sales_representative_id', $restrictedRepId))
                    ->where(function ($query) use ($searchTerm, $normalized): void {
                        $query->where('name', 'like', "%{$searchTerm}%")
                            ->orWhere('phone', 'like', "%{$searchTerm}%")
                            ->orWhereRaw(
                                "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                                ["%{$normalized}%"]
                            );
                    })
                    ->take(5)
                    ->get();
            }

            if ($partyType !== 'customer' && $canViewSuppliers) {
                $suppliers = Supplier::query()
                    ->whereNull('deleted_at')
                    ->where(function ($query) use ($searchTerm, $normalized): void {
                        $query->where('name', 'like', "%{$searchTerm}%")
                            ->orWhere('phone', 'like', "%{$searchTerm}%")
                            ->orWhereRaw(
                                "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                                ["%{$normalized}%"]
                            );
                    })
                    ->take(5)
                    ->get();
            }

            if ($customers->isEmpty() && $suppliers->isEmpty()) {
                if ($restrictedRepId !== null) {
                    return '⚠️ لم يتم العثور على عميل مسند لك يطابق: ' . $this->fmt->bold($searchTerm);
                }

                $partyLabel = $partyType === 'supplier' ? 'مورد' : ($partyType === 'customer' ? 'عميل' : 'عميل أو مورد');

                return "⚠️ لم يتم العثور على {$partyLabel} يطابق: " . $this->fmt->bold($searchTerm);
            }

            if ($customers->count() === 1 && $suppliers->isEmpty()) {
                return $this->formatSingleCustomerOutput($customers->first(), $scopedNote);
            }

            if ($suppliers->count() === 1 && $customers->isEmpty()) {
                return $this->formatSingleSupplierOutput($suppliers->first(), $scopedNote);
            }

            if ($suppliers->isEmpty()) {
                return $this->formatMultipleCustomersOutput($customers, $scopedNote);
            }

            return $this->formatMultiplePartiesOutput($customers, $suppliers, $scopedNote);
        } catch (Throwable $e) {
            Log::error('PartyBalanceQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج رصيد الحساب حالياً، يرجى المحاولة لاحقاً.';
        }
    }

    protected function formatSingleCustomerOutput(Customer $customer, ?string $scopedNote): string
    {
        $balance = (float) $customer->current_balance;
        $status  = $this->getBalanceStatusText($balance);

        $lines = [
            'الاسم: ' . $this->fmt->bold((string) $customer->name),
            'الهاتف: ' . ($customer->phone ?: 'غير مسجل'),
            'الرصيد: ' . $this->fmt->bold($this->fmt->money(abs($balance))),
            "الحالة: {$status}",
        ];

        return $this->fmt->joinSections([
            $this->fmt->header('📄', 'رصيد العميل'),
            implode("\n", $lines),
            $scopedNote,
        ]);
    }

    protected function formatMultipleCustomersOutput($customers, ?string $scopedNote): string
    {
        $blocks = [];

        foreach ($customers as $index => $customer) {
            $balance = (float) $customer->current_balance;
            $status  = $this->getBalanceStatusText($balance);
            $details = [
                $this->fmt->bold($this->fmt->money(abs($balance))) . " · {$status}",
            ];
            if (!empty($customer->phone)) {
                $details[] = "الهاتف: {$customer->phone}";
            }

            $blocks[] = $this->fmt->numbered($index + 1, (string) $customer->name, $details);
        }

        return $this->fmt->joinSections([
            $this->fmt->header('🔍', 'أكثر من عميل مطابق'),
            implode("\n", $blocks),
            'أرسل الاسم كاملاً أو رقم الهاتف للتحديد.',
            $scopedNote,
        ]);
    }

    protected function formatSingleSupplierOutput(Supplier $supplier, ?string $scopedNote): string
    {
        $balance = (float) $supplier->current_balance;
        $status  = $this->getSupplierBalanceStatusText($balance);

        $lines = [
            'الاسم: ' . $this->fmt->bold((string) $supplier->name),
            'الهاتف: ' . ($supplier->phone ?: 'غير مسجل'),
            'الرصيد: ' . $this->fmt->bold($this->fmt->money(abs($balance))),
            "الحالة: {$status}",
        ];

        return $this->fmt->joinSections([
            $this->fmt->header('📄', 'رصيد المورد'),
            implode("\n", $lines),
            $scopedNote,
        ]);
    }

    protected function formatMultiplePartiesOutput($customers, $suppliers, ?string $scopedNote): string
    {
        $blocks = [];
        $index  = 1;

        foreach ($customers as $customer) {
            $balance  = (float) $customer->current_balance;
            $status   = $this->getBalanceStatusText($balance);
            $blocks[] = $this->fmt->numbered($index++, (string) $customer->name, [
                'عميل · ' . $this->fmt->bold($this->fmt->money(abs($balance))),
                $status,
            ]);
        }

        foreach ($suppliers as $supplier) {
            $balance  = (float) $supplier->current_balance;
            $status   = $this->getSupplierBalanceStatusText($balance);
            $blocks[] = $this->fmt->numbered($index++, (string) $supplier->name, [
                'مورد · ' . $this->fmt->bold($this->fmt->money(abs($balance))),
                $status,
            ]);
        }

        return $this->fmt->joinSections([
            $this->fmt->header('🔍', 'أكثر من حساب مطابق'),
            implode("\n", $blocks),
            'أرسل الاسم بدقة أو حدد (عميل / مورد).',
            $scopedNote,
        ]);
    }

    protected function getBalanceStatusText(float $balance): string
    {
        if ($balance > 0) {
            return 'مدين (مستحق على العميل للشركة) 🔴';
        }
        if ($balance < 0) {
            return 'دائن (مستحق للعميل على الشركة) 🟢';
        }

        return 'خالص (متوازن) ⚪';
    }

    protected function getSupplierBalanceStatusText(float $balance): string
    {
        if ($balance > 0) {
            return 'دائن (مستحق للمورد على الشركة) 🔴';
        }
        if ($balance < 0) {
            return 'مدين (دفعة مقدمة عند المورد) 🟢';
        }

        return 'خالص (متوازن) ⚪';
    }

    protected function normalizeArabic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }
}
