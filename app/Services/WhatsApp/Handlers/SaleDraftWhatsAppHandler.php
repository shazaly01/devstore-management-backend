<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemStock;
use App\Models\ItemUnit;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\SaleService;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class SaleDraftWhatsAppHandler implements QueryHandlerInterface
{
    public function __construct(
        protected SaleService $saleService
    ) {}

    public function getIntentName(): string
    {
        return 'create_sale_draft';
    }

    public function getDescription(): string
    {
        return 'إنشاء مسودة فاتورة مبيعات (Draft) عبر الواتساب بانتظار المراجعة والاعتماد من النظام دون خصم مخزون أو قيد محاسبي.';
    }

    public function handle(array $parsedIntent): string
    {
        /** @var User|null $user */
        $user = $parsedIntent['user'] ?? null;
        if (!$user) {
            return '⛔ لإنشاء مسودات الفواتير عبر الواتساب، يجب أولاً ربط رقم هاتفك بحساب مستخدم داخل النظام.';
        }

        $customerSearch = trim((string) ($parsedIntent['customer_name'] ?? $parsedIntent['party_name'] ?? ''));
        $rawItems = is_array($parsedIntent['items'] ?? null) ? $parsedIntent['items'] : [];

        if ($customerSearch === '' || empty($rawItems)) {
            return "⚠️ لإنشاء مسودة فاتورة، يرجى ذكر *اسم العميل* و *الأصناف والكميات*.\n\n"
                . "📌 *مثال:*\n"
                . "`فاتورة لصيدلية الأمل: 10 بنادول، 5 أوجمنتين آجل`";
        }

        $customer = $this->findCustomer($customerSearch);
        if (!$customer) {
            return "❌ لم نجد عميلاً مسجلاً بالاسم: \"{$customerSearch}\".\n"
                . 'يرجى التأكد من اسم العميل المسجل في النظام والمحاولة مجدداً.';
        }

        $storeId = $user->store_id ?: Store::query()->orderBy('id')->value('id');
        if (!$storeId) {
            return '⚠️ لا يوجد مخزن مسجل في النظام لإصدار مسودة الفاتورة.';
        }

        $costCenterId = $this->resolveCostCenterId($user);
        $paymentType = $this->resolvePaymentType($parsedIntent['payment_type'] ?? null);
        $currency = config('app.currency', 'SDG');
        $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);
        $today = Carbon::today()->toDateString();

        $aggregatedItems = [];
        $itemSummaries = [];
        $unmatchedItems = [];
        $warnings = [];

        foreach ($rawItems as $rawRow) {
            if (!is_array($rawRow)) {
                continue;
            }

            $itemName = trim((string) ($rawRow['name'] ?? ''));
            $qty = (float) ($rawRow['qty'] ?? $rawRow['quantity'] ?? 0);
            $requestedUnit = isset($rawRow['unit']) ? trim((string) $rawRow['unit']) : null;

            if ($itemName === '' || $qty <= 0) {
                if ($itemName !== '') {
                    $unmatchedItems[] = "{$itemName} (كمية غير صالحة)";
                }
                continue;
            }

            $item = $this->findItem($itemName);
            if (!$item) {
                $unmatchedItems[] = $itemName;
                continue;
            }

            $itemUnit = $this->resolveItemUnit($item, $requestedUnit);
            if (!$itemUnit) {
                $unmatchedItems[] = "{$item->name} (لا توجد وحدة مسجلة)";
                continue;
            }

            $unitPrice = $this->resolveSellingPrice($itemUnit, $customer->price_list_id);
            $unitName = $itemUnit->unit?->name ?? 'وحدة';
            $unitFactor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);
            $lineKey = $item->id . ':' . $itemUnit->id;

            if (!isset($aggregatedItems[$lineKey])) {
                $aggregatedItems[$lineKey] = [
                    'item'         => $item,
                    'item_unit'    => $itemUnit,
                    'unit_name'    => $unitName,
                    'unit_factor'  => $unitFactor,
                    'item_id'      => $item->id,
                    'item_unit_id' => $itemUnit->id,
                    'quantity'     => 0.0,
                    'unit_price'   => $unitPrice,
                ];
            }

            $aggregatedItems[$lineKey]['quantity'] = round($aggregatedItems[$lineKey]['quantity'] + $qty, 4);
        }

        if (empty($aggregatedItems)) {
            $unmatchedText = !empty($unmatchedItems)
                ? "\nالأصناف غير المطابقة: " . implode('، ', $unmatchedItems)
                : '';

            return "❌ لم يتم التمكن من مطابقة أي صنف من الأصناف المطلوبة لإنشاء المسودة.{$unmatchedText}";
        }

        $saleItemsPayload = [];
        $subtotal = 0.0;

        foreach ($aggregatedItems as $row) {
            /** @var Item $item */
            $item = $row['item'];
            $lineTotal = round($row['quantity'] * $row['unit_price'], 2);
            $subtotal = round($subtotal + $lineTotal, 2);

            $saleItemsPayload[] = [
                'item_id'         => $row['item_id'],
                'item_unit_id'    => $row['item_unit_id'],
                'quantity'        => $row['quantity'],
                'unit_price'      => $row['unit_price'],
                'subtotal'        => $lineTotal,
                'discount_amount' => 0.00,
                'grand_total'     => $lineTotal,
            ];

            $requiredBaseQty = round($row['quantity'] * $row['unit_factor'], 4);
            $stockInfo = $this->inspectAvailability($item, (int) $storeId, $batchesEnabled, $today);
            $hasShortage = $stockInfo['available_base'] + 0.0001 < $requiredBaseQty;

            if ($hasShortage) {
                $warnings[] = "نقص رصيد للصنف ({$item->name}): المطلوب {$requiredBaseQty} والمتوفر {$stockInfo['available_base']}.";
            }

            $itemSummaries[] = [
                'name'          => $item->name,
                'qty'           => $row['quantity'],
                'unit_name'     => $row['unit_name'],
                'unit_price'    => $row['unit_price'],
                'line_total'    => $lineTotal,
                'has_shortage'  => $hasShortage,
                'available'     => $stockInfo['available_base'],
                'base_unit'     => $item->baseUnit?->name ?? 'وحدة',
                'nearest_exp'   => $stockInfo['nearest_expiry'],
            ];
        }

        // تنبيه تجاوز حد الائتمان للعميل (تنبيه فقط بدون منع حفظ المسودة)
        $creditLimit = (float) ($customer->credit_limit ?? 0);
        $currentBalance = (float) ($customer->current_balance ?? 0);
        $creditWarning = null;
        if ($paymentType === 'credit' && $creditLimit > 0 && ($currentBalance + $subtotal) > $creditLimit) {
            $projected = round($currentBalance + $subtotal, 2);
            $creditWarning = "العميل سيتجاوز حد الائتمان (" . number_format($creditLimit, 0) . " {$currency})؛ الرصيد المتوقع: " . number_format($projected, 0) . " {$currency}.";
            $warnings[] = $creditWarning;
        }

        $notesParts = ["مسودة مرسلة عبر الواتساب بواسطة: {$user->full_name}"];
        if (!empty($unmatchedItems)) {
            $notesParts[] = 'أصناف لم تُطابق: ' . implode('، ', $unmatchedItems);
        }
        if (!empty($warnings)) {
            $notesParts[] = 'تنبيهات: ' . implode(' | ', $warnings);
        }
        $notes = mb_substr(implode("\n", $notesParts), 0, 990);

        $salesRepId = $user->sales_representative_id ?: $customer->sales_representative_id;

        try {
            $sale = $this->saleService->createSale([
                'invoice_type'            => 'sale',
                'status'                  => Sale::STATUS_DRAFT,
                'source'                  => Sale::SOURCE_WHATSAPP,
                'store_id'                => (int) $storeId,
                'cost_center_id'          => $costCenterId,
                'treasury_id'             => $paymentType === 'cash' ? $user->treasury_id : null,
                'bank_id'                 => $paymentType === 'card' ? $user->bank_id : null,
                'customer_id'             => $customer->id,
                'sales_representative_id' => $salesRepId,
                'invoice_date'            => now()->format('Y-m-d H:i:s'),
                'payment_type'            => $paymentType,
                'subtotal'                => $subtotal,
                'discount_amount'         => 0.00,
                'tax_amount'              => 0.00,
                'grand_total'             => $subtotal,
                'notes'                   => $notes,
                'items'                   => $saleItemsPayload,
            ], $user->id);

            return $this->formatSuccessMessage(
                $sale,
                $customer,
                $paymentType,
                $itemSummaries,
                $unmatchedItems,
                $creditWarning,
                $currency
            );
        } catch (Throwable $e) {
            Log::error('❌ [WA-SaleDraft] فشل إنشاء مسودة الفاتورة عبر الواتساب', [
                'user_id'     => $user->id,
                'customer_id' => $customer->id,
                'error'       => $e->getMessage(),
            ]);

            return '⚠️ تعذر حفظ مسودة الفاتورة حالياً: ' . $e->getMessage();
        }
    }

    protected function formatSuccessMessage(
        Sale $sale,
        Customer $customer,
        string $paymentType,
        array $itemSummaries,
        array $unmatchedItems,
        ?string $creditWarning,
        string $currency
    ): string {
        $paymentLabels = [
            'cash'   => 'نقدي',
            'card'   => 'بنك / شبكة',
            'credit' => 'آجل',
        ];

        $out = "📝 *تم إنشاء مسودة فاتورة مبيعات بنجاح*\n";
        $out .= "-----------------------------------\n";
        $out .= "📄 *رقم المسودة*: #{$sale->invoice_number}\n";
        $out .= "👤 *العميل*: {$customer->name}\n";
        $out .= '💳 *طريقة الدفع*: ' . ($paymentLabels[$paymentType] ?? $paymentType) . "\n";
        $out .= "📌 *الحالة*: مسودة (بانتظار المراجعة والاعتماد)\n";
        $out .= "-----------------------------------\n";
        $out .= "📦 *الأصناف المسجلة:*\n";

        foreach ($itemSummaries as $idx => $line) {
            $num = $idx + 1;
            $qtyStr = $this->formatQty($line['qty']);
            $priceStr = number_format((float) $line['unit_price'], 0);
            $totalStr = number_format((float) $line['line_total'], 0);
            $statusIcon = $line['has_shortage'] ? '⚠️' : '✅';

            $out .= "{$num}. *{$line['name']}* — {$qtyStr} {$line['unit_name']} × {$priceStr} = *{$totalStr} {$currency}* {$statusIcon}\n";
            if ($line['has_shortage']) {
                $out .= "   └ المتوفر بالمخزن: " . $this->formatQty($line['available']) . " {$line['base_unit']}\n";
            }
            if (!empty($line['nearest_exp'])) {
                $out .= "   └ أقرب صلاحية: {$line['nearest_exp']}\n";
            }
        }

        $out .= "-----------------------------------\n";
        $out .= '💵 *الإجمالي التقديري*: *' . number_format((float) $sale->grand_total, 0) . " {$currency}*\n";

        if (!empty($unmatchedItems)) {
            $out .= "\n⚠️ *أصناف لم تُضف (غير مطابقة)*: " . implode('، ', $unmatchedItems) . "\n";
        }

        if ($creditWarning !== null) {
            $out .= "\n🚨 *تنبيه ائتمان*: {$creditWarning}\n";
        }

        $out .= "\nℹ️ لم يتم خصم المخزون أو ترحيل أي قيد مالي بعد، ويمكن للمحاسب مراجعتها واعتمادها من النظام.";

        return trim($out);
    }

    protected function findCustomer(string $search): ?Customer
    {
        $normalized = $this->normalizeArabic($search);

        return Customer::query()
            ->where(function ($q) use ($search, $normalized) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhereRaw(
                        "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                        ["%{$normalized}%"]
                    );
            })
            ->orderByRaw('CASE WHEN name = ? THEN 1 WHEN name LIKE ? THEN 2 ELSE 3 END', [$search, "{$search}%"])
            ->first();
    }

    protected function findItem(string $search): ?Item
    {
        $normalized = $this->normalizeArabic($search);

        return Item::query()
            ->with(['baseUnit', 'units.unit', 'units.prices'])
            ->where('is_active', true)
            ->where(function ($q) use ($search, $normalized) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhereRaw(
                        "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                        ["%{$normalized}%"]
                    )
                    ->orWhereHas('barcodes', function ($bQ) use ($search) {
                        $bQ->where('barcode', $search);
                    });
            })
            ->orderByRaw('CASE WHEN name = ? THEN 1 WHEN name LIKE ? THEN 2 ELSE 3 END', [$search, "{$search}%"])
            ->first();
    }

    protected function resolveItemUnit(Item $item, ?string $requestedUnit): ?ItemUnit
    {
        if ($item->units->isEmpty()) {
            return null;
        }

        if (!empty($requestedUnit)) {
            $normalizedUnit = $this->normalizeArabic($requestedUnit);
            $matched = $item->units->first(function (ItemUnit $u) use ($normalizedUnit) {
                $name = $this->normalizeArabic((string) ($u->unit?->name ?? ''));

                return $name !== '' && ($name === $normalizedUnit || str_contains($name, $normalizedUnit) || str_contains($normalizedUnit, $name));
            });

            if ($matched) {
                return $matched;
            }
        }

        $baseUnit = $item->units->first(function (ItemUnit $u) use ($item) {
            return (int) $u->unit_id === (int) $item->base_unit_id || (float) $u->conversion_factor === 1.0;
        });

        return $baseUnit ?? $item->units->first();
    }

    protected function resolveSellingPrice(ItemUnit $itemUnit, ?int $priceListId): float
    {
        if ($priceListId) {
            $listPrice = $itemUnit->prices->first(fn ($p) => (int) $p->price_list_id === $priceListId && (float) $p->price > 0);
            if ($listPrice) {
                return round((float) $listPrice->price, 2);
            }
        }

        if ((float) ($itemUnit->price ?? 0) > 0) {
            return round((float) $itemUnit->price, 2);
        }

        $fallbackPrice = $itemUnit->prices->first(fn ($p) => (float) $p->price > 0);

        return $fallbackPrice ? round((float) $fallbackPrice->price, 2) : 0.0;
    }

    /**
     * @return array{available_base: float, nearest_expiry: ?string}
     */
    protected function inspectAvailability(Item $item, int $storeId, bool $batchesEnabled, string $today): array
    {
        if ($batchesEnabled && $item->usesBatchTracking()) {
            $validBatches = ItemBatch::query()
                ->where('item_id', $item->id)
                ->where('store_id', $storeId)
                ->where('is_active', true)
                ->where('current_quantity', '>', 0.0001)
                ->where(function ($q) use ($today) {
                    $q->whereNull('expiry_date')
                        ->orWhereDate('expiry_date', '>=', $today);
                })
                ->orderBy('expiry_date')
                ->get();

            $nearest = $validBatches->first(fn ($b) => $b->expiry_date !== null);

            return [
                'available_base' => round((float) $validBatches->sum('current_quantity'), 4),
                'nearest_expiry' => $nearest?->expiry_date?->format('Y/m/d'),
            ];
        }

        $stock = (float) (ItemStock::query()
            ->where('item_id', $item->id)
            ->where('store_id', $storeId)
            ->value('current_quantity') ?? 0.0);

        $nearestExpiry = !empty($item->expiry_date)
            ? Carbon::parse($item->expiry_date)->format('Y/m/d')
            : null;

        return [
            'available_base' => round($stock, 4),
            'nearest_expiry' => $nearestExpiry,
        ];
    }

    protected function resolveCostCenterId(User $user): ?int
    {
        $defaultId = $user->resolveDefaultCostCenterId();
        if ($defaultId) {
            return $defaultId;
        }

        if (!CostCenter::hasActiveLeafCenters()) {
            return null;
        }

        $leaf = CostCenter::query()
            ->where('is_active', true)
            ->get()
            ->first(fn (CostCenter $center) => !$center->hasChildren());

        return $leaf?->id;
    }

    protected function resolvePaymentType(?string $raw): string
    {
        $value = strtolower(trim((string) $raw));

        return in_array($value, ['cash', 'card', 'credit'], true) ? $value : 'credit';
    }

    protected function normalizeArabic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }

    protected function formatQty(float $qty): string
    {
        return fmod($qty, 1.0) == 0.0
            ? (string) (int) $qty
            : rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');
    }
}
