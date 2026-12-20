<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Sale;
use App\Models\User;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppCostCenterResolverService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class LatestInvoiceQueryHandler implements QueryHandlerInterface
{
    protected WhatsAppUserResolverService $userResolver;
    protected WhatsAppMessageFormatter $fmt;
    protected WhatsAppCostCenterResolverService $costCenters;

    /**
     * @var array<string, string>
     */
    protected array $paymentTypeLabels = [
        'cash'     => 'كاش',
        'card'     => 'بنك/شبكة',
        'bank'     => 'تحويل بنكي',
        'transfer' => 'تحويل بنكي',
        'credit'   => 'آجل',
    ];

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
        return 'latest_invoice';
    }

    public function getDescription(): string
    {
        return 'استعلام عن تفاصيل أحدث فاتورة مبيعات مؤكدة لعميل محدد بالاسم أو الهاتف.';
    }

    public function handle(array $parsedIntent): string
    {
        $search = trim((string) (
            $parsedIntent['party_name']
            ?? $parsedIntent['customer_name']
            ?? $parsedIntent['customer']
            ?? $parsedIntent['search']
            ?? ''
        ));

        if ($search === '') {
            return "⚠️ يرجى تحديد اسم العميل أو هاتفه.\nمثال: " . $this->fmt->code('آخر فاتورة لعميل طارق');
        }

        $rawCenter = $parsedIntent['cost_center'] ?? $parsedIntent['branch'] ?? null;
        $resolved  = $this->costCenters->resolve(is_string($rawCenter) ? $rawCenter : null);

        if ($resolved['not_found'] && $resolved['query'] !== null) {
            return $this->costCenters->notFoundMessage($resolved['query']);
        }

        /** @var User|null $user */
        $user            = $parsedIntent['user'] ?? null;
        $restrictedRepId = $this->userResolver->isRestrictedToOwnRepresentative($user)
            ? (int) $user->sales_representative_id
            : null;
        $costCenterIds   = $resolved['ids'];

        try {
            $invoice = $this->findLatestInvoice($search, $restrictedRepId, $costCenterIds);

            if (!$invoice) {
                if ($restrictedRepId !== null) {
                    return '❌ لم نجد فواتير مؤكدة لعميل مسند لك يطابق: ' . $this->fmt->bold($search);
                }

                $scopeText = $resolved['cost_center'] !== null ? " في {$resolved['cost_center']->name}" : '';

                return '❌ لم نجد فواتير مؤكدة للعميل: ' . $this->fmt->bold($search) . $scopeText;
            }

            return $this->formatWhatsAppInvoice($invoice);
        } catch (Throwable $e) {
            Log::error('LatestInvoiceQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج تفاصيل الفاتورة حالياً، يرجى المحاولة لاحقاً.';
        }
    }

    /**
     * @param  array<int, int>  $costCenterIds
     */
    protected function findLatestInvoice(string $search, ?int $restrictedRepId = null, array $costCenterIds = []): ?Sale
    {
        $normalized = str_replace(
            ['أ', 'إ', 'آ', 'ى', 'ة'],
            ['ا', 'ا', 'ا', 'ي', 'ه'],
            mb_strtolower(trim($search), 'UTF-8')
        );

        return Sale::query()
            ->with([
                'customer',
                'costCenter',
                'items.item',
                'items.itemUnit.unit',
            ])
            ->whereNull('deleted_at')
            ->where('status', Sale::STATUS_CONFIRMED)
            ->when(!empty($costCenterIds), fn ($q) => $q->whereIn('cost_center_id', $costCenterIds))
            ->when($restrictedRepId !== null, function ($q) use ($restrictedRepId): void {
                $q->where(function ($scope) use ($restrictedRepId): void {
                    $scope->where('sales_representative_id', $restrictedRepId)
                        ->orWhereHas('customer', fn ($c) => $c->where('sales_representative_id', $restrictedRepId));
                });
            })
            ->where(function ($q) use ($search, $normalized): void {
                $q->where('customer_name_text', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cQ) use ($search, $normalized): void {
                        $cQ->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")
                            ->orWhereRaw(
                                "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                                ["%{$normalized}%"]
                            );
                    });
            })
            ->orderBy('created_at', 'desc')
            ->first();
    }

    protected function formatWhatsAppInvoice(Sale $sale): string
    {
        $customerName  = $sale->customer->name ?? $sale->customer_name_text ?? 'عميل نقدي';
        $customerPhone = $sale->customer->phone ?? null;
        $invoiceDate   = $this->fmt->formatDate($sale->invoice_date ?: $sale->created_at);
        $paymentLabel  = $this->paymentTypeLabels[$sale->payment_type] ?? (string) $sale->payment_type;

        $metaLines = [
            'رقم الفاتورة: ' . $this->fmt->code((string) $sale->invoice_number),
            "العميل: {$customerName}",
        ];
        if (!empty($customerPhone)) {
            $metaLines[] = "📞 {$customerPhone}";
        }
        $metaLines[] = "التاريخ: {$invoiceDate}";
        $metaLines[] = "الدفع: {$paymentLabel}";

        if ($this->costCenters->hasCostCenters() && $sale->costCenter !== null) {
            $metaLines[] = "المركز: {$sale->costCenter->name}";
        }

        $itemLines = [];
        foreach ($sale->items as $index => $item) {
            $itemName  = $item->item->name ?? 'صنف غير محدد';
            $unitName  = $item->itemUnit?->unit?->name ?? 'وحدة';
            $qtyText   = $this->fmt->qty((float) $item->quantity);
            $unitPrice = $this->fmt->money((float) $item->unit_price, false);
            $lineTotal = $this->fmt->money((float) $item->grand_total);

            $itemLines[] = $this->fmt->numbered($index + 1, $itemName, [
                "{$qtyText} {$unitName} × {$unitPrice} = " . $this->fmt->bold($lineTotal),
            ]);
        }

        $totalLines = [];
        if ((float) $sale->discount_amount > 0) {
            $totalLines[] = 'الخصم: ' . $this->fmt->money((float) $sale->discount_amount);
        }
        if ((float) $sale->tax_amount > 0) {
            $totalLines[] = 'الضريبة: ' . $this->fmt->money((float) $sale->tax_amount);
        }
        $totalLines[] = '💰 ' . $this->fmt->bold('الصافي: ' . $this->fmt->money((float) $sale->grand_total));

        $notes = !empty($sale->notes) ? 'ملاحظات: ' . $this->fmt->italic((string) $sale->notes) : null;

        return $this->fmt->card([
            $this->fmt->header('🧾', 'آخر فاتورة مبيعات'),
            implode("\n", $metaLines),
            !empty($itemLines) ? $this->fmt->itemList($itemLines) : null,
            implode("\n", $totalLines),
            $notes,
        ]);
    }
}
