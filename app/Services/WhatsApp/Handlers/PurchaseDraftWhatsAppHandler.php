<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\CostCenter;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Purchase;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PurchaseService;
use App\Services\StoreUnitPolicyService;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\PendingActionStoreService;
use App\Services\WhatsApp\WhatsAppCatalogMatcherService;
use App\Services\WhatsApp\WhatsAppDraftSessionService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class PurchaseDraftWhatsAppHandler implements QueryHandlerInterface
{
    protected PendingActionStoreService $pendingActions;
    protected WhatsAppUserResolverService $userResolver;
    protected WhatsAppCatalogMatcherService $matcher;
    protected WhatsAppDraftSessionService $draftSessions;
    protected WhatsAppMessageFormatter $fmt;

    public function __construct(
        protected PurchaseService $purchaseService,
        ?PendingActionStoreService $pendingActions = null,
        ?WhatsAppUserResolverService $userResolver = null,
        ?WhatsAppCatalogMatcherService $matcher = null,
        ?WhatsAppDraftSessionService $draftSessions = null,
        ?WhatsAppMessageFormatter $fmt = null
    ) {
        $this->pendingActions = $pendingActions ?? app(PendingActionStoreService::class);
        $this->userResolver   = $userResolver ?? app(WhatsAppUserResolverService::class);
        $this->matcher        = $matcher ?? app(WhatsAppCatalogMatcherService::class);
        $this->draftSessions  = $draftSessions ?? app(WhatsAppDraftSessionService::class);
        $this->fmt            = $fmt ?? app(WhatsAppMessageFormatter::class);
    }

    public function getIntentName(): string
    {
        return 'create_purchase_draft';
    }

    public function getDescription(): string
    {
        return 'إنشاء مسودة فاتورة مشتريات (Draft) عبر الواتساب دون أثر مخزني أو قيد محاسبي أو تعديل أسعار البيع.';
    }

    public function handle(array $parsedIntent): string
    {
        /** @var User|null $user */
        $user = $parsedIntent['user'] ?? null;
        if (!$user) {
            return '⛔ لإنشاء مسودات فواتير المشتريات عبر الواتساب، يجب أولاً ربط رقم هاتفك بحساب مستخدم داخل النظام.';
        }

        // تنفيذ مباشر لمسودة سبق تأكيدها عبر رد (تأكيد)
        if (!empty($parsedIntent['confirmed_draft']) && is_array($parsedIntent['confirmed_draft'])) {
            $phone = trim((string) ($parsedIntent['sender_phone'] ?? ''));
            if ($phone !== '') {
                $this->draftSessions->forget($phone);
            }
            return $this->persistConfirmedDraft($user, $parsedIntent['confirmed_draft']);
        }

        $senderPhone    = trim((string) ($parsedIntent['sender_phone'] ?? ''));
        $inputSource    = (string) ($parsedIntent['_input_source'] ?? 'text');
        $transcript     = trim((string) ($parsedIntent['transcript'] ?? ''));
        $currencyCode   = strtoupper(trim((string) ($parsedIntent['currency_code'] ?? '')));
        $supplierSearch = trim((string) ($parsedIntent['supplier_name'] ?? $parsedIntent['party_name'] ?? ''));
        $rawItems       = is_array($parsedIntent['items'] ?? null) ? $parsedIntent['items'] : [];

        if ($supplierSearch === '' && !empty($rawItems) && $senderPhone !== '') {
            $itemCount = count($rawItems);
            $this->pendingActions->put($senderPhone, [
                'stage'  => 'awaiting_party',
                'intent' => 'create_purchase_draft',
                'data'   => [
                    'invoice_type'  => 'purchase',
                    'items'         => $rawItems,
                    'payment_type'  => $parsedIntent['payment_type'] ?? null,
                    'currency_code' => $currencyCode !== '' ? $currencyCode : null,
                    'input_source'  => $inputSource,
                    'transcript'    => $transcript !== '' ? $transcript : null,
                ],
            ]);
            $this->draftSessions->put($senderPhone, [
                'invoice_type'  => 'purchase',
                'party_id'      => null,
                'party_name'    => null,
                'payment_type'  => $parsedIntent['payment_type'] ?? null,
                'currency_code' => $currencyCode !== '' ? $currencyCode : null,
                'input_source'  => $inputSource,
                'transcript'    => $transcript !== '' ? $transcript : null,
                'items'         => $rawItems,
            ]);

            $transcriptLine = $transcript !== '' ? "\n🗣️ " . $this->fmt->italic($transcript) : '';

            return "📦 " . $this->fmt->bold("تم استخراج {$itemCount} صنف لمسودة مشتريات") . $transcriptLine . "\n\n"
                . "🏭 " . $this->fmt->bold('من أي مورد هذه الفاتورة؟') . "\n"
                . "أرسل اسم المورد (مع كاش / آجل / بنك إن رغبت).\n"
                . 'مثال: ' . $this->fmt->code('شركة النيل للأدوية آجل') . "\n"
                . 'أو أرسل ' . $this->fmt->code('إلغاء') . ' للتراجع.';
        }

        if ($supplierSearch === '' || empty($rawItems)) {
            $transcriptHint = $transcript !== '' ? "\n🗣️ *ما تم فهمه*: _{$transcript}_\n" : '';

            return "⚠️ لإنشاء مسودة فاتورة مشتريات، يرجى ذكر *اسم المورد* و *الأصناف والكميات*.{$transcriptHint}\n\n"
                . "📌 *مثال:*\n"
                . "`فاتورة مشتريات من شركة النيل: 20 بنادول، 10 أوجمنتين آجل`";
        }

        $supplierMatch = $this->matcher->findSupplier($supplierSearch);
        $supplier      = $supplierMatch['match'];
        if (!$supplier) {
            if ($senderPhone !== '') {
                $this->pendingActions->put($senderPhone, [
                    'stage'  => 'awaiting_party',
                    'intent' => 'create_purchase_draft',
                    'data'   => [
                        'invoice_type'  => 'purchase',
                        'items'         => $rawItems,
                        'payment_type'  => $parsedIntent['payment_type'] ?? null,
                        'currency_code' => $currencyCode !== '' ? $currencyCode : null,
                        'input_source'  => $inputSource,
                        'transcript'    => $transcript !== '' ? $transcript : null,
                    ],
                ]);
                $this->draftSessions->put($senderPhone, [
                    'invoice_type'  => 'purchase',
                    'party_id'      => null,
                    'party_name'    => null,
                    'payment_type'  => $parsedIntent['payment_type'] ?? null,
                    'currency_code' => $currencyCode !== '' ? $currencyCode : null,
                    'input_source'  => $inputSource,
                    'transcript'    => $transcript !== '' ? $transcript : null,
                    'items'         => $rawItems,
                ]);

                return "❌ لم أجد مورداً مسجلاً بالاسم: \"{$supplierSearch}\".\n"
                    . "ℹ️ ما زلت أحتفظ بالأصناف المستخرجة — أرسل *اسم مورد آخر* (أو *إلغاء* للتراجع).";
            }

            return "❌ لم نجد مورداً مسجلاً بالاسم: \"{$supplierSearch}\".\n"
                . 'يرجى التأكد من اسم المورد المسجل في النظام والمحاولة مجدداً.';
        }

        $storeId = $user->store_id ?: Store::query()->orderBy('id')->value('id');
        if (!$storeId) {
            return '⚠️ لا يوجد مخزن مسجل في النظام لإصدار مسودة المشتريات.';
        }
        $storeModel = Store::find((int) $storeId);

        $costCenterId   = $this->resolveCostCenterId($user);
        $paymentType    = $this->resolvePaymentType($parsedIntent['payment_type'] ?? null);
        $baseCurrency   = $this->fmt->currency();
        $isForeignCurr  = $currencyCode !== '' && !in_array($currencyCode, ['SDG', 'ج.س'], true);
        $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);

        $aggregatedItems       = [];
        $itemSummaries         = [];
        $unmatchedItems        = [];
        $warnings              = [];
        $missingBatchCount     = 0;

        foreach ($rawItems as $rawRow) {
            if (!is_array($rawRow)) {
                continue;
            }

            $itemName      = trim((string) ($rawRow['name'] ?? ''));
            $altItemName   = isset($rawRow['alt_name']) ? trim((string) $rawRow['alt_name']) : null;
            $qty           = (float) ($rawRow['qty'] ?? $rawRow['quantity'] ?? 0);
            $requestedUnit = isset($rawRow['unit']) ? trim((string) $rawRow['unit']) : null;
            $providedCost  = isset($rawRow['unit_cost']) && is_numeric($rawRow['unit_cost']) && (float) $rawRow['unit_cost'] > 0
                ? round((float) $rawRow['unit_cost'], 4)
                : null;
            $batchNumber   = isset($rawRow['batch_number']) && trim((string) $rawRow['batch_number']) !== ''
                ? trim((string) $rawRow['batch_number'])
                : null;
            $expiryDate    = $this->parseExpiryDate($rawRow['expiry_date'] ?? null);

            if ($itemName === '' || $qty <= 0) {
                if ($itemName !== '') {
                    $unmatchedItems[] = "{$itemName} (كمية غير صالحة)";
                }
                continue;
            }

            $itemMatch = $this->matcher->findItem($itemName, $altItemName, ['baseUnit', 'units.unit', 'barcodes']);
            $item      = $itemMatch['match'];
            if (!$item) {
                $detailParts = ["{$qty}"];
                if ($requestedUnit) {
                    $detailParts[] = $requestedUnit;
                }
                if ($providedCost !== null) {
                    $detailParts[] = 'تكلفة ' . $this->formatNumber($providedCost);
                }
                $unmatchedItems[] = "{$itemName} (" . implode(' / ', $detailParts) . ')';
                continue;
            }

            $itemUnit = $this->resolveItemUnit($item, $requestedUnit, $storeModel);
            if (!$itemUnit) {
                $unmatchedItems[] = "{$item->name} (لا توجد وحدة مسجلة)";
                continue;
            }

            $unitCost = $providedCost !== null
                ? $providedCost
                : round((float) ($itemUnit->cost ?? 0), 4);
            $unitName = $itemUnit->unit?->name ?? 'وحدة';
            $lineKey  = $item->id . ':' . $itemUnit->id . ':' . ($batchNumber ?? '');

            if (!isset($aggregatedItems[$lineKey])) {
                $aggregatedItems[$lineKey] = [
                    'item'              => $item,
                    'item_unit'         => $itemUnit,
                    'unit_name'         => $unitName,
                    'item_id'           => $item->id,
                    'item_unit_id'      => $itemUnit->id,
                    'quantity'          => 0.0,
                    'unit_cost'         => $unitCost,
                    'cost_from_invoice' => $providedCost !== null,
                    'batch_number'      => $batchNumber,
                    'expiry_date'       => $expiryDate,
                    'alternatives'      => $itemMatch['alternatives'],
                    'fuzzy'             => $itemMatch['fuzzy'],
                    'raw_name'          => $itemName,
                ];
            }

            $aggregatedItems[$lineKey]['quantity'] = round($aggregatedItems[$lineKey]['quantity'] + $qty, 4);
        }

        if (empty($aggregatedItems)) {
            $unmatchedText = !empty($unmatchedItems)
                ? "\nالأصناف غير المطابقة:\n• " . implode("\n• ", $unmatchedItems)
                : '';

            return "❌ لم يتم التمكن من مطابقة أي صنف مسجل في الدليل لإنشاء مسودة المشتريات.{$unmatchedText}";
        }

        $purchaseItemsPayload = [];
        $subtotal             = 0.0;

        foreach ($aggregatedItems as $row) {
            /** @var Item $item */
            $item      = $row['item'];
            $lineTotal = round($row['quantity'] * $row['unit_cost'], 2);
            $subtotal  = round($subtotal + $lineTotal, 2);

            if ($batchesEnabled && $item->usesBatchTracking() && (empty($row['batch_number']) || empty($row['expiry_date']))) {
                $missingBatchCount++;
            }

            $purchaseItemsPayload[] = [
                'item_id'         => $row['item_id'],
                'item_unit_id'    => $row['item_unit_id'],
                'batch_number'    => $row['batch_number'],
                'expiry_date'     => $row['expiry_date'],
                'quantity'        => $row['quantity'],
                'unit_cost'       => $row['unit_cost'],
                'profit_margin'   => (float) ($item->profit_margin ?? 0),
                'subtotal'        => $lineTotal,
                'discount_amount' => 0.00,
                'grand_total'     => $lineTotal,
            ];

            $itemSummaries[] = [
                'name'              => $item->name,
                'raw_name'          => $row['raw_name'],
                'qty'               => $row['quantity'],
                'unit_name'         => $row['unit_name'],
                'unit_cost'         => $row['unit_cost'],
                'cost_from_invoice' => $row['cost_from_invoice'],
                'line_total'        => $lineTotal,
                'batch_number'      => $row['batch_number'],
                'expiry_date'       => $row['expiry_date'],
                'alternatives'      => $row['alternatives'],
                'fuzzy'             => $row['fuzzy'],
            ];
        }

        if ($isForeignCurr) {
            $warnings[] = "الفاتورة بعملة أجنبية ({$currencyCode}) — يرجى مراجعة العملة وسعر الصرف قبل الاعتماد.";
        }
        if ($missingBatchCount > 0) {
            $warnings[] = "توجد {$missingBatchCount} أصناف ينقصها رقم التشغيلة/الصلاحية — يجب إكمالها قبل الاعتماد.";
        }

        $notesParts = ["مسودة مشتريات مرسلة عبر الواتساب بواسطة: {$user->full_name}"];
        if (!empty($unmatchedItems)) {
            $notesParts[] = 'أصناف جديدة/غير مطابقة: ' . implode(' | ', $unmatchedItems);
        }
        if (!empty($warnings)) {
            $notesParts[] = 'تنبيهات: ' . implode(' | ', $warnings);
        }
        $notes = mb_substr(implode("\n", $notesParts), 0, 990);

        $purchasePayload = [
            'invoice_type'    => 'purchase',
            'status'          => Purchase::STATUS_DRAFT,
            'update_pricing'  => false, // حماية: ممنوع تعديل أسعار البيع قبل مراجعة المحاسب
            'store_id'        => (int) $storeId,
            'cost_center_id'  => $costCenterId,
            'treasury_id'     => $paymentType === 'cash' ? $user->treasury_id : null,
            'bank_id'         => $paymentType === 'card' ? $user->bank_id : null,
            'supplier_id'     => $supplier->id,
            'invoice_date'    => now()->format('Y-m-d H:i:s'),
            'payment_type'    => $paymentType,
            'subtotal'        => $subtotal,
            'discount_amount' => 0.00,
            'tax_amount'      => 0.00,
            'grand_total'     => $subtotal,
            'notes'           => $notes,
            'items'           => $purchaseItemsPayload,
        ];

        $displayCurrency = $isForeignCurr ? $currencyCode : $baseCurrency;
        $canSwitchToSale = $this->userResolver->canHandleIntent($user, 'create_sale_draft');

        // مسودات المشتريات تمر دائماً بمعاينة وتأكيد قبل الحفظ
        if ($senderPhone !== '') {
            $this->pendingActions->put($senderPhone, [
                'stage'  => 'confirm_draft',
                'intent' => 'create_purchase_draft',
                'data'   => [
                    'purchase_payload' => $purchasePayload,
                    'supplier_id'      => $supplier->id,
                    'payment_type'     => $paymentType,
                    'item_summaries'   => $itemSummaries,
                    'unmatched_items'  => $unmatchedItems,
                    'warnings'         => $warnings,
                    'currency'         => $displayCurrency,
                    'raw_items'        => $rawItems,
                    'input_source'     => $inputSource,
                    'transcript'       => $transcript !== '' ? $transcript : null,
                    'currency_code'    => $currencyCode !== '' ? $currencyCode : null,
                ],
            ]);
            $this->draftSessions->put($senderPhone, [
                'invoice_type'  => 'purchase',
                'party_id'      => $supplier->id,
                'party_name'    => $supplier->name,
                'payment_type'  => $paymentType,
                'currency_code' => $currencyCode !== '' ? $currencyCode : null,
                'input_source'  => $inputSource,
                'transcript'    => $transcript !== '' ? $transcript : null,
                'items'         => $rawItems,
            ]);

            return $this->formatPreviewMessage(
                $supplier,
                $paymentType,
                $subtotal,
                $itemSummaries,
                $unmatchedItems,
                $warnings,
                $displayCurrency,
                $inputSource,
                $transcript,
                $supplierMatch['alternatives'],
                $canSwitchToSale,
                !empty($parsedIntent['_force_full_summary'])
            );
        }

        return $this->persistConfirmedDraft($user, [
            'purchase_payload' => $purchasePayload,
            'supplier_id'      => $supplier->id,
            'payment_type'     => $paymentType,
            'item_summaries'   => $itemSummaries,
            'unmatched_items'  => $unmatchedItems,
            'warnings'         => $warnings,
            'currency'         => $displayCurrency,
        ]);
    }

    /**
     * حفظ مسودة المشتريات فعلياً عبر PurchaseService مع ضمان update_pricing = false.
     *
     * @param  array<string, mixed>  $confirmedData
     */
    protected function persistConfirmedDraft(User $user, array $confirmedData): string
    {
        $purchasePayload = is_array($confirmedData['purchase_payload'] ?? null) ? $confirmedData['purchase_payload'] : [];
        $supplierId      = (int) ($confirmedData['supplier_id'] ?? $purchasePayload['supplier_id'] ?? 0);
        $supplier        = $supplierId > 0 ? Supplier::find($supplierId) : null;
        $paymentType     = (string) ($confirmedData['payment_type'] ?? $purchasePayload['payment_type'] ?? 'credit');
        $itemSummaries   = is_array($confirmedData['item_summaries'] ?? null) ? $confirmedData['item_summaries'] : [];
        $unmatchedItems  = is_array($confirmedData['unmatched_items'] ?? null) ? $confirmedData['unmatched_items'] : [];
        $warnings        = is_array($confirmedData['warnings'] ?? null) ? $confirmedData['warnings'] : [];
        $currency        = (string) ($confirmedData['currency'] ?? $this->fmt->currency());

        if (empty($purchasePayload) || !$supplier) {
            return '⚠️ انتهت صلاحية بيانات مسودة المشتريات المعلقة. يرجى إعادة إرسال الطلب.';
        }

        $purchasePayload['status']         = Purchase::STATUS_DRAFT;
        $purchasePayload['update_pricing'] = false;
        $purchasePayload['invoice_date']   = now()->format('Y-m-d H:i:s');

        try {
            $purchase = $this->purchaseService->createPurchase($purchasePayload, $user->id);

            return $this->formatSuccessMessage(
                $purchase,
                $supplier,
                $paymentType,
                $itemSummaries,
                $unmatchedItems,
                $warnings,
                $currency
            );
        } catch (Throwable $e) {
            Log::error('❌ [WA-PurchaseDraft] فشل إنشاء مسودة المشتريات عبر الواتساب', [
                'user_id'     => $user->id,
                'supplier_id' => $supplier->id,
                'error'       => $e->getMessage(),
            ]);

            return '⚠️ تعذر حفظ مسودة المشتريات حالياً: ' . $e->getMessage();
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $itemSummaries
     * @param  array<int, string>  $unmatchedItems
     * @param  array<int, string>  $warnings
     * @param  array<int, string>  $supplierAlternatives
     */
    protected function formatPreviewMessage(
        Supplier $supplier,
        string $paymentType,
        float $subtotal,
        array $itemSummaries,
        array $unmatchedItems,
        array $warnings,
        string $currency,
        string $inputSource,
        string $transcript,
        array $supplierAlternatives,
        bool $canSwitchToSale,
        bool $forceFullSummary = false
    ): string {
        $paymentLabels = ['cash' => 'نقدي', 'card' => 'بنك', 'credit' => 'آجل'];
        $paymentLabel  = $paymentLabels[$paymentType] ?? $paymentType;

        $totalItemLines = count($itemSummaries);
        $isCompact      = !$forceFullSummary && $totalItemLines > 12;
        $displayLines   = $isCompact ? array_slice($itemSummaries, -5, 5, true) : $itemSummaries;

        $hasFuzzyOrAlt = false;
        $hasSystemCost = false;
        foreach ($itemSummaries as $checkLine) {
            if (!empty($checkLine['fuzzy']) || !empty($checkLine['alternatives'])) {
                $hasFuzzyOrAlt = true;
            }
            if (empty($checkLine['cost_from_invoice'])) {
                $hasSystemCost = true;
            }
        }

        $headerLines = [
            $this->fmt->header('🧾', 'معاينة مسودة فاتورة مشتريات', "{$supplier->name} · {$paymentLabel}"),
        ];
        if (!empty($supplierAlternatives)) {
            $headerLines[] = 'مشابه: ' . implode('، ', $supplierAlternatives);
        }
        if ($transcript !== '' && ($hasFuzzyOrAlt || !empty($unmatchedItems))) {
            $headerLines[] = '🗣️ ' . $this->fmt->italic($transcript);
        }

        $bodyLines = [];
        if ($isCompact) {
            $hiddenCount = $totalItemLines - count($displayLines);
            $bodyLines[] = $this->fmt->italic("...{$hiddenCount} أصناف سابقة") . ' · أرسل ' . $this->fmt->code('ملخص') . ' للكل';
        }

        $blocks = [];
        foreach ($displayLines as $idx => $line) {
            $num      = $idx + 1;
            $qtyStr   = $this->formatNumber((float) $line['qty']);
            $costStr  = $this->formatNumber((float) $line['unit_cost']);
            $totalStr = number_format((float) $line['line_total'], 0);

            $details = [
                "{$qtyStr} {$line['unit_name']} × {$costStr} = " . $this->fmt->bold($totalStr),
            ];

            if (!empty($line['fuzzy']) && !empty($line['raw_name']) && $line['raw_name'] !== $line['name']) {
                $details[] = '⚠️ بدلاً من: ' . $this->fmt->italic((string) $line['raw_name']);
            }
            if (!empty($line['alternatives'])) {
                $details[] = 'مشابه: ' . implode('، ', $line['alternatives']);
            }
            if (!empty($line['batch_number']) || !empty($line['expiry_date'])) {
                $meta = [];
                if (!empty($line['batch_number'])) {
                    $meta[] = "تشغيلة {$line['batch_number']}";
                }
                if (!empty($line['expiry_date'])) {
                    $meta[] = $line['expiry_date'];
                }
                $details[] = implode(' · ', $meta);
            }

            $blocks[] = $this->fmt->numbered($num, (string) $line['name'], $details);
        }

        $bodyLines[] = $this->fmt->itemList($blocks);

        $totalSection = '💰 ' . $this->fmt->bold('الإجمالي: ' . number_format($subtotal, 0) . " {$currency}");
        if ($hasSystemCost) {
            $totalSection .= "\n" . $this->fmt->italic('التكلفة من النظام · لا تتغير أسعار البيع.');
        }

        $alertLines = [];
        if (!empty($unmatchedItems)) {
            $alertLines[] = "⚠️ *غير مطابقة (تُسجّل بالملاحظات)*:\n• " . implode("\n• ", $unmatchedItems);
        }
        if (!empty($warnings)) {
            $alertLines[] = '🚨 ' . implode("\n🚨 ", $warnings);
        }

        $aiMode        = strtolower(trim((string) config('services.whatsapp_ai.mode', 'deepseek')));
        $geminiEnabled = in_array($aiMode, ['hybrid', 'gemini'], true) && trim((string) config('services.gemini.key', '')) !== '';

        $hints = [$geminiEnabled ? 'أضف بصوت/صورة' : 'أضف صنفاً', $this->fmt->code('احذف 1')];
        if ($canSwitchToSale) {
            $hints[] = $this->fmt->code('مبيعات');
        }

        $actionSection = "✅ *تأكيد*  |  ❎ *إلغاء*\n" . implode(' · ', $hints);

        return $this->fmt->card([
            implode("\n", $headerLines),
            implode("\n", $bodyLines),
            $totalSection,
            !empty($alertLines) ? implode("\n", $alertLines) : null,
            $actionSection,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $itemSummaries
     * @param  array<int, string>  $unmatchedItems
     * @param  array<int, string>  $warnings
     */
    protected function formatSuccessMessage(
        Purchase $purchase,
        Supplier $supplier,
        string $paymentType,
        array $itemSummaries,
        array $unmatchedItems,
        array $warnings,
        string $currency
    ): string {
        $paymentLabels = ['cash' => 'نقدي', 'card' => 'بنك', 'credit' => 'آجل'];
        $paymentLabel  = $paymentLabels[$paymentType] ?? $paymentType;

        $alertLines = [];
        if (!empty($unmatchedItems)) {
            $alertLines[] = '⚠️ غير مطابقة (بالملاحظات): ' . count($unmatchedItems);
        }
        if (!empty($warnings)) {
            $alertLines[] = '🚨 ' . implode("\n🚨 ", $warnings);
        }

        return $this->fmt->card([
            $this->fmt->header('✅', 'تم إنشاء مسودة فاتورة مشتريات بنجاح', "{$supplier->name} · {$paymentLabel}"),
            'رقم المسودة: ' . $this->fmt->code((string) $purchase->invoice_number) . "\nالأصناف: " . count($itemSummaries),
            '💰 ' . $this->fmt->bold('الإجمالي: ' . number_format((float) $purchase->grand_total, 0) . " {$currency}"),
            !empty($alertLines) ? implode("\n", $alertLines) : null,
            $this->fmt->italic('مسودة بانتظار اعتماد المحاسب — بدون أثر مخزني أو تعديل أسعار.'),
        ]);
    }

    /**
     * @return array{match: ?Supplier, ambiguous: bool, alternatives: array<int, string>}
     */
    protected function findSupplierWithAlternatives(string $search): array
    {
        $normalized = $this->normalizeArabic($search);

        $candidates = Supplier::query()
            ->where(function ($q) use ($search, $normalized) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhereRaw(
                        "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                        ["%{$normalized}%"]
                    );
            })
            ->orderByRaw('CASE WHEN name = ? THEN 1 WHEN name LIKE ? THEN 2 ELSE 3 END', [$search, "{$search}%"])
            ->limit(4)
            ->get();

        if ($candidates->isEmpty()) {
            return ['match' => null, 'ambiguous' => false, 'alternatives' => []];
        }

        $first        = $candidates->first();
        $isExact      = $this->normalizeArabic((string) $first->name) === $normalized || (string) $first->phone === $search;
        $ambiguous    = !$isExact && $candidates->count() > 1;
        $alternatives = $ambiguous ? $candidates->slice(1)->pluck('name')->values()->all() : [];

        return [
            'match'        => $first,
            'ambiguous'    => $ambiguous,
            'alternatives' => $alternatives,
        ];
    }

    /**
     * @return array{match: ?Item, ambiguous: bool, fuzzy: bool, alternatives: array<int, string>}
     */
    protected function findItemWithAlternatives(string $search): array
    {
        $normalized = $this->normalizeArabic($search);

        $candidates = Item::query()
            ->with(['baseUnit', 'units.unit', 'barcodes'])
            ->where('is_active', true)
            ->where(function ($q) use ($search, $normalized) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhereRaw(
                        "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                        ["%{$normalized}%"]
                    )
                    ->orWhereHas('barcodes', fn ($bQ) => $bQ->where('barcode', $search));
            })
            ->orderByRaw('CASE WHEN name = ? THEN 1 WHEN name LIKE ? THEN 2 ELSE 3 END', [$search, "{$search}%"])
            ->limit(4)
            ->get();

        if ($candidates->isNotEmpty()) {
            $first        = $candidates->first();
            $exactBarcode = $first->barcodes->contains(fn ($b) => (string) $b->barcode === $search);
            $isExact      = $exactBarcode || $this->normalizeArabic((string) $first->name) === $normalized;
            $ambiguous    = !$isExact && $candidates->count() > 1;
            $alternatives = $ambiguous ? $candidates->slice(1)->pluck('name')->values()->all() : [];

            return ['match' => $first, 'ambiguous' => $ambiguous, 'fuzzy' => false, 'alternatives' => $alternatives];
        }

        $fuzzyKey = $this->normalizePhoneticArabic($search);
        if (mb_strlen($fuzzyKey) < 3) {
            return ['match' => null, 'ambiguous' => false, 'fuzzy' => false, 'alternatives' => []];
        }

        $catalog = Item::query()->select(['id', 'name'])->where('is_active', true)->limit(500)->get();
        $scored  = [];

        foreach ($catalog as $row) {
            $candidateKey = $this->normalizePhoneticArabic((string) $row->name);
            if ($candidateKey === '') {
                continue;
            }
            if (str_contains($candidateKey, $fuzzyKey) || str_contains($fuzzyKey, $candidateKey)) {
                $scored[] = ['id' => $row->id, 'name' => $row->name, 'score' => 92.0];
                continue;
            }
            similar_text($fuzzyKey, $candidateKey, $percent);
            if ($percent >= 72.0) {
                $scored[] = ['id' => $row->id, 'name' => $row->name, 'score' => $percent];
            }
        }

        if (empty($scored)) {
            return ['match' => null, 'ambiguous' => false, 'fuzzy' => false, 'alternatives' => []];
        }

        usort($scored, fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $topMatch = Item::query()->with(['baseUnit', 'units.unit', 'barcodes'])->find($scored[0]['id']);
        if (!$topMatch) {
            return ['match' => null, 'ambiguous' => false, 'fuzzy' => false, 'alternatives' => []];
        }

        $alternatives = array_map(fn (array $s): string => (string) $s['name'], array_slice($scored, 1, 2));

        return ['match' => $topMatch, 'ambiguous' => count($scored) > 1, 'fuzzy' => true, 'alternatives' => $alternatives];
    }

    protected function resolveItemUnit(Item $item, ?string $requestedUnit, ?Store $store = null): ?ItemUnit
    {
        if ($item->units->isEmpty()) {
            return null;
        }

        if ($store && $store->wholesale_only && $item->item_type !== 'service') {
            $allowedUnits = app(StoreUnitPolicyService::class)->resolveAllowedWholesaleUnits($item);

            if (!empty($requestedUnit)) {
                $normalizedUnit = $this->normalizeArabic($requestedUnit);
                $matched        = $allowedUnits->first(function (ItemUnit $u) use ($normalizedUnit) {
                    $name = $this->normalizeArabic((string) ($u->unit?->name ?? ''));

                    return $name !== '' && ($name === $normalizedUnit || str_contains($name, $normalizedUnit) || str_contains($normalizedUnit, $name));
                });

                if ($matched) {
                    return $matched;
                }
            }

            return $allowedUnits->first() ?? $item->units->first();
        }

        if (!empty($requestedUnit)) {
            $normalizedUnit = $this->normalizeArabic($requestedUnit);
            $matched        = $item->units->first(function (ItemUnit $u) use ($normalizedUnit) {
                $name = $this->normalizeArabic((string) ($u->unit?->name ?? ''));

                return $name !== '' && ($name === $normalizedUnit || str_contains($name, $normalizedUnit) || str_contains($normalizedUnit, $name));
            });

            if ($matched) {
                return $matched;
            }
        }

        return $item->units->first(fn (ItemUnit $u) => (int) $u->unit_id === (int) $item->base_unit_id || (float) $u->conversion_factor === 1.0)
            ?? $item->units->first();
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

        return CostCenter::query()
            ->where('is_active', true)
            ->get()
            ->first(fn (CostCenter $center) => !$center->hasChildren())?->id;
    }

    protected function resolvePaymentType(?string $raw): string
    {
        $value = strtolower(trim((string) $raw));

        return in_array($value, ['cash', 'card', 'credit'], true) ? $value : 'credit';
    }

    protected function parseExpiryDate(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($raw))->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    protected function normalizeArabic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }

    protected function normalizePhoneticArabic(string $text): string
    {
        $normalized = $this->normalizeArabic($text);
        $normalized = str_replace(['غ', 'ق', 'ج', 'ؤ', 'ئ', 'ط', 'ذ', 'ظ', 'ص', 'ض'], ['ق', 'ق', 'ق', 'و', 'ي', 'ت', 'ز', 'ز', 'س', 'د'], $normalized);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $normalized));
    }

    protected function formatNumber(float $val): string
    {
        return fmod($val, 1.0) == 0.0
            ? number_format($val, 0)
            : rtrim(rtrim(number_format($val, 2, '.', ','), '0'), '.');
    }
}
