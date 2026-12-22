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
use App\Services\StoreUnitPolicyService;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\PendingActionStoreService;
use App\Services\WhatsApp\WhatsAppCatalogMatcherService;
use App\Services\WhatsApp\WhatsAppDraftItemsPreviewService;
use App\Services\WhatsApp\WhatsAppDraftSessionService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use App\Services\WhatsApp\WhatsAppPersonaService;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class SaleDraftWhatsAppHandler implements QueryHandlerInterface
{
    protected PendingActionStoreService $pendingActions;
    protected WhatsAppUserResolverService $userResolver;
    protected WhatsAppCatalogMatcherService $matcher;
    protected WhatsAppDraftSessionService $draftSessions;
    protected WhatsAppMessageFormatter $fmt;

    public function __construct(
        protected SaleService $saleService,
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

        // تنفيذ مباشر لمسودة سبق تأكيدها من المستخدم عبر رد (تأكيد)
        if (!empty($parsedIntent['confirmed_draft']) && is_array($parsedIntent['confirmed_draft'])) {
            $phone = trim((string) ($parsedIntent['sender_phone'] ?? ''));
            if ($phone !== '') {
                $this->draftSessions->forget($phone);
            }
            return $this->persistConfirmedDraft($user, $parsedIntent['confirmed_draft']);
        }

        $senderPhone = trim((string) ($parsedIntent['sender_phone'] ?? ''));
        $inputSource = (string) ($parsedIntent['_input_source'] ?? 'text');
        $transcript  = trim((string) ($parsedIntent['transcript'] ?? ''));
        $forceConfirm = !empty($parsedIntent['_requires_confirmation']);

        $customerSearch = trim((string) ($parsedIntent['customer_name'] ?? $parsedIntent['party_name'] ?? ''));
        $rawItems = is_array($parsedIntent['items'] ?? null) ? $parsedIntent['items'] : [];

        $rawItems = array_values($rawItems);

        if ($customerSearch === '' && !empty($rawItems) && $senderPhone !== '') {
            $this->pendingActions->put($senderPhone, [
                'stage'  => 'awaiting_party',
                'intent' => 'create_sale_draft',
                'data'   => [
                    'invoice_type'  => 'sale',
                    'items'         => $rawItems,
                    'payment_type'  => $parsedIntent['payment_type'] ?? null,
                    'currency_code' => $parsedIntent['currency_code'] ?? null,
                    'input_source'  => $inputSource,
                    'transcript'    => $transcript !== '' ? $transcript : null,
                ],
            ]);
            $this->draftSessions->put($senderPhone, [
                'invoice_type'  => 'sale',
                'party_id'      => null,
                'party_name'    => null,
                'payment_type'  => $parsedIntent['payment_type'] ?? null,
                'currency_code' => $parsedIntent['currency_code'] ?? null,
                'input_source'  => $inputSource,
                'transcript'    => $transcript !== '' ? $transcript : null,
                'items'         => $rawItems,
            ]);

            return $this->renderAwaitingCustomerPreview($user, $rawItems, null);
        }

        if ($customerSearch === '' || empty($rawItems)) {
            // نص التسجيل يظهر فقط عند فشل استخراج أي صنف ليعرف المستخدم ما سُمع
            $transcriptHint = ($transcript !== '' && empty($rawItems))
                ? "\n🗣️ سمعت: " . $this->fmt->italic($transcript) . ' وما لقيت فيها أصناف.'
                : '';

            return "⚠️ عشان أعمل مسودة محتاج *اسم العميل* و*الأصناف بكمياتها*.{$transcriptHint}\n\n"
                . 'مثلاً: ' . $this->fmt->code('فاتورة لصيدلية الأمل: 10 بنادول، 5 أوجمنتين آجل');
        }

        $customerMatch = $this->matcher->findCustomer($customerSearch);
        $customer      = $customerMatch['match'];
        if (!$customer) {
            if ($senderPhone !== '') {
                $this->pendingActions->put($senderPhone, [
                    'stage'  => 'awaiting_party',
                    'intent' => 'create_sale_draft',
                    'data'   => [
                        'invoice_type'  => 'sale',
                        'items'         => $rawItems,
                        'payment_type'  => $parsedIntent['payment_type'] ?? null,
                        'currency_code' => $parsedIntent['currency_code'] ?? null,
                        'input_source'  => $inputSource,
                        'transcript'    => $transcript !== '' ? $transcript : null,
                    ],
                ]);
                $this->draftSessions->put($senderPhone, [
                    'invoice_type'  => 'sale',
                    'party_id'      => null,
                    'party_name'    => null,
                    'payment_type'  => $parsedIntent['payment_type'] ?? null,
                    'currency_code' => $parsedIntent['currency_code'] ?? null,
                    'input_source'  => $inputSource,
                    'transcript'    => $transcript !== '' ? $transcript : null,
                    'items'         => $rawItems,
                ]);

                return $this->renderAwaitingCustomerPreview($user, $rawItems, $customerSearch);
            }

            return "❌ لم نجد عميلاً مسجلاً بالاسم: \"{$customerSearch}\".\n"
                . 'اتأكد من اسم العميل المسجل في النظام وجرّب تاني.';
        }

        $customerAmbiguous    = $customerMatch['ambiguous'];
        $customerAlternatives = $customerMatch['alternatives'];

        $storeId = $user->store_id ?: Store::query()->orderBy('id')->value('id');
        if (!$storeId) {
            return '⚠️ لا يوجد مخزن مسجل في النظام لإصدار مسودة الفاتورة.';
        }
        $storeModel = Store::find((int) $storeId);
        $unitPolicy = app(StoreUnitPolicyService::class);

        $costCenterId = $this->resolveCostCenterId($user);
        $paymentType = $this->resolvePaymentType($parsedIntent['payment_type'] ?? null);
        $currency = $this->fmt->currency();
        $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);
        $today = Carbon::today()->toDateString();

        $aggregatedItems = [];
        $itemSummaries = [];
        $unmatchedItems = [];
        $warnings = [];
        $hasFuzzyOrAmbiguousItem = false;
        $unmatchedRows = [];
        $preview = app(WhatsAppDraftItemsPreviewService::class);

        foreach ($rawItems as $rawIdx => $rawRow) {
            if (!is_array($rawRow)) {
                continue;
            }

            // رقم السطر = ترتيب الصنف في رسالة المستخدم (نفس ترقيم أوامر احذف/بدّل/عدّل)
            $rowNo         = $rawIdx + 1;
            $itemName      = trim((string) ($rawRow['name'] ?? ''));
            $altItemName   = isset($rawRow['alt_name']) ? trim((string) $rawRow['alt_name']) : null;
            $qty           = (float) ($rawRow['qty'] ?? $rawRow['quantity'] ?? 0);
            $requestedUnit = isset($rawRow['unit']) ? trim((string) $rawRow['unit']) : null;

            if ($itemName === '' || $qty <= 0) {
                if ($itemName !== '') {
                    $unmatchedItems[] = "{$itemName} (كمية غير صالحة)";
                    $unmatchedRows[]  = $preview->missingRow($rowNo, $itemName, 'الكمية ما واضحة، عدّلها أو احذفه');
                }
                continue;
            }

            $itemMatch = $this->matcher->findItem($itemName, $altItemName, ['baseUnit', 'units.unit', 'units.prices', 'barcodes']);
            $item      = $itemMatch['match'];
            if (!$item) {
                $unmatchedItems[] = $itemName;
                $unmatchedRows[]  = $preview->missingRow($rowNo, $itemName, 'ما لقيته في الأصناف، بدّله أو احذفه', $preview->qtyText($qty, $requestedUnit));
                continue;
            }

            if ($itemMatch['ambiguous'] || $itemMatch['fuzzy']) {
                $hasFuzzyOrAmbiguousItem = true;
            }

            $itemUnit = $this->resolveItemUnit($item, $requestedUnit, $storeModel);
            if (!$itemUnit) {
                $unmatchedItems[] = "{$item->name} (لا توجد وحدة مسجلة)";
                $unmatchedRows[]  = $preview->missingRow($rowNo, (string) $item->name, 'الصنف ده ما عنده وحدة مسجلة في النظام');
                continue;
            }
            if ($storeModel && $storeModel->wholesale_only && $requestedUnit) {
                $minUnit = $unitPolicy->resolveMinWholesaleUnit($item);
                if ($minUnit && (int) $itemUnit->id === (int) $minUnit->id) {
                    $normalizedReq = $this->normalizeArabic($requestedUnit);
                    $selectedName = $this->normalizeArabic((string) ($minUnit->unit?->name ?? ''));
                    if ($normalizedReq !== '' && $selectedName !== '' && $normalizedReq !== $selectedName && !str_contains($selectedName, $normalizedReq) && !str_contains($normalizedReq, $selectedName)) {
                        $warnings[] = "تم تحويل الصنف ({$item->name}) تلقائياً لوحدة ({$minUnit->unit?->name}) لأن المخزن يعمل بالجملة فقط.";
                    }
                }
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
                    'alternatives' => $itemMatch['alternatives'],
                    'fuzzy'        => $itemMatch['fuzzy'],
                    'raw_name'     => $itemName,
                    'row_nos'      => [],
                ];
            }

            $aggregatedItems[$lineKey]['quantity']  = round($aggregatedItems[$lineKey]['quantity'] + $qty, 4);
            $aggregatedItems[$lineKey]['row_nos'][] = $rowNo;
        }

        if (empty($aggregatedItems)) {
            if ($senderPhone !== '' && !empty($unmatchedRows)) {
                // إبقاء الجلسة حية حتى يستبدل المستخدم الأصناف بالنص أو الصوت بدل إعادة الطلب من الأول
                $this->draftSessions->put($senderPhone, [
                    'invoice_type'  => 'sale',
                    'party_id'      => $customer->id,
                    'party_name'    => $customer->name,
                    'payment_type'  => $parsedIntent['payment_type'] ?? null,
                    'currency_code' => $parsedIntent['currency_code'] ?? null,
                    'input_source'  => $inputSource,
                    'transcript'    => $transcript !== '' ? $transcript : null,
                    'items'         => $rawItems,
                ]);

                return $this->fmt->card([
                    $this->fmt->header('🧾', 'مسودة مبيعات', (string) $customer->name),
                    '❌ ما لقيت ولا صنف من دي في النظام:',
                    app(WhatsAppDraftItemsPreviewService::class)->renderRows($unmatchedRows, true),
                    app(WhatsAppDraftItemsPreviewService::class)->editHint() . "\nأو رسّل " . $this->fmt->code('إلغاء'),
                ]);
            }

            $unmatchedText = !empty($unmatchedItems)
                ? "\nالأصناف الما لقيتها: " . implode('، ', $unmatchedItems)
                : '';

            return "❌ ما قدرت أطابق ولا صنف من الأصناف المطلوبة.{$unmatchedText}";
        }

        $saleItemsPayload = [];
        $subtotal = 0.0;

        $hasAnyShortage = false;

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
                $hasAnyShortage = true;
                $reqText = ($storeModel && $storeModel->wholesale_only)
                    ? $unitPolicy->formatErrorStockLabel($storeModel, $item, $requiredBaseQty)
                    : (string) $requiredBaseQty;
                $availText = ($storeModel && $storeModel->wholesale_only)
                    ? $unitPolicy->formatErrorStockLabel($storeModel, $item, $stockInfo['available_base'])
                    : (string) $stockInfo['available_base'];
                $warnings[] = "نقص رصيد للصنف ({$item->name}): المطلوب {$reqText} والمتوفر {$availText}.";
            }

            $displayAvail = ($storeModel && $storeModel->wholesale_only)
                ? $unitPolicy->formatQuantityForStore($storeModel, $item, $stockInfo['available_base'])
                : null;

            $itemSummaries[] = [
                'name'          => $item->name,
                'raw_name'      => $row['raw_name'] ?? $item->name,
                'qty'           => $row['quantity'],
                'unit_name'     => $row['unit_name'],
                'unit_price'    => $row['unit_price'],
                'line_total'    => $lineTotal,
                'has_shortage'  => $hasShortage,
                'available'     => $displayAvail ? $displayAvail['quantity'] : $stockInfo['available_base'],
                'base_unit'     => $displayAvail ? $displayAvail['unit_name'] : ($item->baseUnit?->name ?? 'وحدة'),
                'nearest_exp'   => $stockInfo['nearest_expiry'],
                'alternatives'  => $row['alternatives'] ?? [],
                'fuzzy'         => (bool) ($row['fuzzy'] ?? false),
                'row_nos'       => $row['row_nos'] ?? [],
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

        $salePayload = [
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
        ];

        $requiresConfirmation = $senderPhone !== '' && (
            $forceConfirm
            || $customerAmbiguous
            || $hasFuzzyOrAmbiguousItem
            || !empty($unmatchedItems)
            || $hasAnyShortage
            || $creditWarning !== null
        );

        $canSwitchToPurchase = $this->userResolver->canHandleIntent($user, 'create_purchase_draft');

        if ($requiresConfirmation) {
            $this->pendingActions->put($senderPhone, [
                'stage'  => 'confirm_draft',
                'intent' => 'create_sale_draft',
                'data'   => [
                    'sale_payload'    => $salePayload,
                    'customer_id'     => $customer->id,
                    'payment_type'    => $paymentType,
                    'item_summaries'  => $itemSummaries,
                    'unmatched_items' => $unmatchedItems,
                    'credit_warning'  => $creditWarning,
                    'currency'        => $currency,
                    'raw_items'       => $rawItems,
                    'input_source'    => $inputSource,
                    'transcript'      => $transcript !== '' ? $transcript : null,
                    'currency_code'   => $parsedIntent['currency_code'] ?? null,
                ],
            ]);
            $this->draftSessions->put($senderPhone, [
                'invoice_type'  => 'sale',
                'party_id'      => $customer->id,
                'party_name'    => $customer->name,
                'payment_type'  => $paymentType,
                'currency_code' => $parsedIntent['currency_code'] ?? null,
                'input_source'  => $inputSource,
                'transcript'    => $transcript !== '' ? $transcript : null,
                'items'         => $rawItems,
            ]);

            return $this->formatPreviewMessage(
                $customer,
                $paymentType,
                $subtotal,
                $itemSummaries,
                $unmatchedItems,
                $creditWarning,
                $currency,
                $inputSource,
                $transcript,
                $customerAlternatives,
                $canSwitchToPurchase,
                !empty($parsedIntent['_force_full_summary']),
                $unmatchedRows
            );
        }

        return $this->persistConfirmedDraft($user, [
            'sale_payload'    => $salePayload,
            'customer_id'     => $customer->id,
            'payment_type'    => $paymentType,
            'item_summaries'  => $itemSummaries,
            'unmatched_items' => $unmatchedItems,
            'credit_warning'  => $creditWarning,
            'currency'        => $currency,
        ]);
    }

    /**
     * حفظ المسودة فعلياً في النظام عبر SaleService بعد التأكيد أو التطابق التام.
     *
     * @param  array<string, mixed>  $confirmedData
     */
    protected function persistConfirmedDraft(User $user, array $confirmedData): string
    {
        $salePayload    = is_array($confirmedData['sale_payload'] ?? null) ? $confirmedData['sale_payload'] : [];
        $customerId     = (int) ($confirmedData['customer_id'] ?? $salePayload['customer_id'] ?? 0);
        $customer       = $customerId > 0 ? Customer::find($customerId) : null;
        $paymentType    = (string) ($confirmedData['payment_type'] ?? $salePayload['payment_type'] ?? 'credit');
        $itemSummaries  = is_array($confirmedData['item_summaries'] ?? null) ? $confirmedData['item_summaries'] : [];
        $unmatchedItems = is_array($confirmedData['unmatched_items'] ?? null) ? $confirmedData['unmatched_items'] : [];
        $creditWarning  = isset($confirmedData['credit_warning']) ? (string) $confirmedData['credit_warning'] : null;
        $currency       = (string) ($confirmedData['currency'] ?? $this->fmt->currency());

        if (empty($salePayload) || !$customer) {
            return '⚠️ انتهت صلاحية بيانات المسودة المعلقة. يرجى إعادة إرسال الطلب.';
        }

        $salePayload['invoice_date'] = now()->format('Y-m-d H:i:s');

        try {
            $sale = $this->saleService->createSale($salePayload, $user->id);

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
            $persona   = app(WhatsAppPersonaService::class);
            $reference = $persona->errorReference();

            Log::error('❌ [WA-SaleDraft] فشل إنشاء مسودة الفاتورة عبر الواتساب', [
                'reference'   => $reference,
                'user_id'     => $user->id,
                'customer_id' => $customer->id,
                'error'       => $e->getMessage(),
            ]);

            return $persona->saveFailedReply($reference);
        }
    }

    /**
     * تنسيق معاينة المسودة قبل الحفظ مع طلب رد (تأكيد) أو (إلغاء).
     *
     * @param  array<int, array<string, mixed>>  $itemSummaries
     * @param  array<int, string>  $unmatchedItems
     * @param  array<int, string>  $customerAlternatives
     */
    protected function formatPreviewMessage(
        Customer $customer,
        string $paymentType,
        float $subtotal,
        array $itemSummaries,
        array $unmatchedItems,
        ?string $creditWarning,
        string $currency,
        string $inputSource,
        string $transcript,
        array $customerAlternatives,
        bool $canSwitchToPurchase = false,
        bool $forceFullSummary = false,
        array $unmatchedRows = []
    ): string {
        $paymentLabels = [
            'cash'   => 'نقدي',
            'card'   => 'بنك',
            'credit' => 'آجل',
        ];
        $paymentLabel = $paymentLabels[$paymentType] ?? $paymentType;

        $preview = app(WhatsAppDraftItemsPreviewService::class);

        $headerLines = [
            $this->fmt->header('🧾', 'معاينة مسودة فاتورة مبيعات', "{$customer->name} · {$paymentLabel}"),
        ];
        if (!empty($customerAlternatives)) {
            $headerLines[] = '⚠️ في كمان عملاء بنفس الاسم: ' . implode('، ', $customerAlternatives);
        }

        // صفوف مرقمة بترتيب رسالة المستخدم: الأصناف المطابقة + غير الموجودة في النظام داخل نفس القائمة
        $rows = [];
        foreach ($itemSummaries as $line) {
            $rowNos   = !empty($line['row_nos']) ? array_values($line['row_nos']) : [count($rows) + 1];
            $qtyStr   = $this->formatQty((float) $line['qty']);
            $priceStr = number_format((float) $line['unit_price'], 0);
            $totalStr = number_format((float) $line['line_total'], 0);

            $details = ["{$qtyStr} {$line['unit_name']} × {$priceStr} = " . $this->fmt->bold($totalStr)];
            if (count($rowNos) > 1) {
                $details[] = 'مجمّع من الأسطر ' . implode('، ', $rowNos);
            }
            $details = array_merge($details, $preview->matchHints(
                (string) ($line['raw_name'] ?? ''),
                (string) $line['name'],
                !empty($line['fuzzy']),
                $line['alternatives'] ?? []
            ));
            if (!empty($line['has_shortage'])) {
                $details[] = '⚠️ المتوفر: ' . $this->formatQty((float) $line['available']) . " {$line['base_unit']} بس";
            }

            $rows[] = ['no' => (int) $rowNos[0], 'title' => (string) $line['name'], 'details' => $details, 'missing' => false];
        }
        foreach ($unmatchedRows as $missingRow) {
            $rows[] = $missingRow;
        }

        $totalSection = '💰 الإجمالي ' . $this->fmt->bold(number_format($subtotal, 0) . " {$currency}")
            . "\n" . $this->fmt->italic('يمكن للمحاسب تعديل المسودة قبل الاعتماد.');

        $alertLines = [];
        if ($creditWarning !== null) {
            $alertLines[] = "🚨 *تنبيه ائتمان*: {$creditWarning}";
        }

        $actionLines = ['✅ رسّل *تأكيد* للحفظ أو *إلغاء*', $preview->editHint()];
        if ($canSwitchToPurchase) {
            $actionLines[] = '🔁 لو هي مشتريات رسّل ' . $this->fmt->code('مشتريات [المورد]');
        }

        return $this->fmt->card([
            implode("\n", $headerLines),
            $preview->renderRows($rows, $forceFullSummary),
            $this->fmt->heavyDivider(),
            $totalSection,
            !empty($alertLines) ? implode("\n", $alertLines) : null,
            implode("\n", $actionLines),
        ]);
    }

    /**
     * معاينة فورية للأصناف المستخرجة بالسعر الافتراضي قبل تحديد العميل (أو عند عدم العثور عليه)،
     * بنفس ترقيم أوامر التصحيح حتى يحذف أو يبدّل المستخدم أي صنف بالنص أو الصوت.
     *
     * @param  array<int, mixed>  $rawItems
     */
    protected function renderAwaitingCustomerPreview(User $user, array $rawItems, ?string $notFoundCustomer): string
    {
        $storeId    = $user->store_id ?: Store::query()->orderBy('id')->value('id');
        $storeModel = $storeId ? Store::find((int) $storeId) : null;
        $currency   = $this->fmt->currency();
        $preview    = app(WhatsAppDraftItemsPreviewService::class);

        $pricer = function (Item $item, ?string $requestedUnit) use ($storeModel): ?array {
            $itemUnit = $this->resolveItemUnit($item, $requestedUnit, $storeModel);
            if (!$itemUnit) {
                return null;
            }

            return [
                'unit_name'  => $itemUnit->unit?->name ?? 'وحدة',
                'unit_price' => $this->resolveSellingPrice($itemUnit, null),
            ];
        };

        $result = $preview->renderInitialList($rawItems, $pricer, 'ما لقيته في الأصناف، بدّله أو احذفه');

        $sections = [
            $this->fmt->header('🧾', "مسودة مبيعات جديدة · {$result['count']} صنف"),
            $result['list'],
            $this->fmt->heavyDivider(),
        ];

        if ($result['total'] > 0) {
            $sections[] = '💰 الإجمالي التقريبي ' . $this->fmt->bold(number_format($result['total'], 0) . " {$currency}")
                . "\n" . $this->fmt->italic('بالسعر الافتراضي، وبيتحدث حسب قائمة أسعار العميل.');
        }

        $partyLines = $notFoundCustomer !== null && $notFoundCustomer !== ''
            ? ["❌ ما لقيت عميل باسم \"{$notFoundCustomer}\".", '👤 رسّل لي اسم العميل الصحيح (وممكن تزيد كاش / آجل / بنك)']
            : ['👤 ' . $this->fmt->bold('الفاتورة دي لمنو؟') . ' رسّل لي اسم العميل (وممكن تزيد كاش / آجل / بنك)'];
        $partyLines[] = 'مثلاً: ' . $this->fmt->code('صيدلية الشفاء آجل');

        $sections[] = implode("\n", $partyLines);
        $sections[] = $preview->editHint();

        return $this->fmt->card($sections);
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
            'card'   => 'بنك',
            'credit' => 'آجل',
        ];
        $paymentLabel = $paymentLabels[$paymentType] ?? $paymentType;

        $blocks = [];
        foreach ($itemSummaries as $idx => $line) {
            $num      = $idx + 1;
            $qtyStr   = $this->formatQty($line['qty']);
            $priceStr = number_format((float) $line['unit_price'], 0);
            $totalStr = number_format((float) $line['line_total'], 0);

            $details = [
                "{$qtyStr} {$line['unit_name']} × {$priceStr} = " . $this->fmt->bold($totalStr),
            ];
            if ($line['has_shortage']) {
                $details[] = '⚠️ المتوفر: ' . $this->formatQty($line['available']) . " {$line['base_unit']}";
            }
            if (!empty($line['nearest_exp'])) {
                $details[] = "صلاحية: {$line['nearest_exp']}";
            }
            $blocks[] = $this->fmt->numbered($num, (string) $line['name'], $details);
        }

        $alertLines = [];
        if (!empty($unmatchedItems)) {
            $alertLines[] = '⚠️ *غير مطابقة*: ' . implode('، ', $unmatchedItems);
        }
        if ($creditWarning !== null) {
            $alertLines[] = "🚨 *تنبيه ائتمان*: {$creditWarning}";
        }

        return $this->fmt->card([
            $this->fmt->header('✅', 'تم إنشاء مسودة فاتورة مبيعات بنجاح', "{$customer->name} · {$paymentLabel}"),
            'رقم المسودة: ' . $this->fmt->code((string) $sale->invoice_number),
            $this->fmt->itemList($blocks),
            '💰 ' . $this->fmt->bold('الإجمالي: ' . number_format((float) $sale->grand_total, 0) . " {$currency}"),
            !empty($alertLines) ? implode("\n", $alertLines) : null,
            $this->fmt->italic('مسودة بانتظار اعتماد المحاسب — بدون خصم مخزون أو قيد مالي.'),
        ]);
    }

    /**
     * البحث عن العميل مع كشف تعدد النتائج المتشابهة لتنبيه المستخدم قبل حفظ المسودة.
     *
     * @return array{match: ?Customer, ambiguous: bool, alternatives: array<int, string>}
     */
    protected function findCustomerWithAlternatives(string $search): array
    {
        $normalized = $this->normalizeArabic($search);

        $candidates = Customer::query()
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

        $first       = $candidates->first();
        $isExact     = $this->normalizeArabic((string) $first->name) === $normalized || (string) $first->phone === $search;
        $ambiguous   = !$isExact && $candidates->count() > 1;
        $alternatives = $ambiguous
            ? $candidates->slice(1)->pluck('name')->values()->all()
            : [];

        return [
            'match'        => $first,
            'ambiguous'    => $ambiguous,
            'alternatives' => $alternatives,
        ];
    }

    /**
     * البحث عن الصنف مع كشف التعدد ومطابقة تقريبية احتياطية لأخطاء التفريغ الصوتي/الإملائي.
     *
     * @return array{match: ?Item, ambiguous: bool, fuzzy: bool, alternatives: array<int, string>}
     */
    protected function findItemWithAlternatives(string $search): array
    {
        $normalized = $this->normalizeArabic($search);

        $candidates = Item::query()
            ->with(['baseUnit', 'units.unit', 'units.prices', 'barcodes'])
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
            ->limit(4)
            ->get();

        if ($candidates->isNotEmpty()) {
            $first        = $candidates->first();
            $exactBarcode = $first->relationLoaded('barcodes')
                ? $first->barcodes->contains(fn ($b) => (string) $b->barcode === $search)
                : false;
            $isExact      = $exactBarcode || $this->normalizeArabic((string) $first->name) === $normalized;
            $ambiguous    = !$isExact && $candidates->count() > 1;
            $alternatives = $ambiguous
                ? $candidates->slice(1)->pluck('name')->values()->all()
                : [];

            return [
                'match'        => $first,
                'ambiguous'    => $ambiguous,
                'fuzzy'        => false,
                'alternatives' => $alternatives,
            ];
        }

        // مطابقة تقريبية ذكية عند فشل LIKE (مثال: أوقمنتين / أوغمنتين / أوجمنتين في التفريغ الصوتي)
        $fuzzyKey = $this->normalizePhoneticArabic($search);
        if (mb_strlen($fuzzyKey) < 3) {
            return ['match' => null, 'ambiguous' => false, 'fuzzy' => false, 'alternatives' => []];
        }

        $catalog = Item::query()
            ->select(['id', 'name'])
            ->where('is_active', true)
            ->limit(500)
            ->get();

        $scored = [];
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
        $topMatch = Item::query()
            ->with(['baseUnit', 'units.unit', 'units.prices'])
            ->find($scored[0]['id']);

        if (!$topMatch) {
            return ['match' => null, 'ambiguous' => false, 'fuzzy' => false, 'alternatives' => []];
        }

        $alternatives = array_map(
            fn (array $s): string => (string) $s['name'],
            array_slice($scored, 1, 2)
        );

        return [
            'match'        => $topMatch,
            'ambiguous'    => count($scored) > 1,
            'fuzzy'        => true,
            'alternatives' => $alternatives,
        ];
    }

    protected function normalizePhoneticArabic(string $text): string
    {
        $normalized = $this->normalizeArabic($text);
        $normalized = str_replace(['غ', 'ق', 'ج', 'ؤ', 'ئ', 'ط', 'ذ', 'ظ', 'ص', 'ض'], ['ق', 'ق', 'ق', 'و', 'ي', 'ت', 'ز', 'ز', 'س', 'د'], $normalized);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $normalized));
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
                $matched = $allowedUnits->first(function (ItemUnit $u) use ($normalizedUnit) {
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
