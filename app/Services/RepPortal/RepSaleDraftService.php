<?php

namespace App\Services\RepPortal;

use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemUnit;
use App\Models\Sale;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Services\ItemService;
use App\Services\SaleService;
use App\Services\Sales\SellingPriceResolver;
use App\Services\StoreUnitPolicyService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * مسودات فواتير المندوب من الجوال:
 * المندوب يختار الأصناف والكميات فقط، والخادم يحدد المخزن والأسعار (قائمة أسعار العميل) والإجماليات،
 * وتُحفظ الفاتورة مسودة بلا أثر مخزني أو مالي حتى يعتمدها مسؤول المبيعات (ويعدّل السعر أو الخصم إن لزم).
 */
class RepSaleDraftService
{
    private const QTY_EPSILON = 0.0001;

    public function __construct(
        protected SaleService $saleService,
        protected ItemService $itemService,
        protected SellingPriceResolver $priceResolver,
        protected StoreUnitPolicyService $unitPolicy
    ) {
    }

    /**
     * إعدادات البيع المتاحة للمندوب حسب المخزن والخزينة المعيّنين لحسابه
     *
     * @return array{enabled: bool, store_name: string|null, cash: bool, stock_control: bool, message: string|null}
     */
    public function saleContext(User $user): array
    {
        $store = $this->findUserStore($user);

        return [
            'enabled'       => $store !== null,
            'store_name'    => $store?->name,
            'cash'          => $user->scopedTreasuryId() !== null,
            'stock_control' => (bool) $user->stock_control,
            'message'       => $store === null ? 'لم يُحدَّد مخزن نشط لحسابك. تواصل مع مدير النظام لتتمكن من إرسال الطلبات.' : null,
        ];
    }

    /**
     * كتالوج الأصناف للمندوب: السعر الخاص بالعميل والرصيد القابل للبيع في مخزن المندوب
     */
    public function searchCatalog(User $user, SalesRepresentative $rep, int $customerId, ?string $search): LengthAwarePaginator
    {
        $customer = $this->resolveRepCustomer($rep, $customerId, 'customer_id');
        $store = $this->requireUserStore($user);

        $filters = [
            'is_active' => true,
            'for_sale'  => true,
        ];
        $search = trim((string) $search);
        if ($search !== '') {
            $filters['search'] = $search;
        }
        if ((bool) $user->stock_control) {
            $filters['only_in_stock'] = true;
        }

        $priceListId = $customer->price_list_id ? (int) $customer->price_list_id : null;

        return $this->itemService
            ->searchWithStock($filters, (int) $store->id)
            ->through(fn (Item $item) => $this->describeItem($item, $store, $user, $priceListId));
    }

    /**
     * معاينة الطلب قبل الإرسال: الأسعار والإجماليات والتنبيهات كما ستُحفظ تماماً
     *
     * @return array<string, mixed>
     */
    public function preview(User $user, SalesRepresentative $rep, array $data): array
    {
        $customer = $this->resolveRepCustomer($rep, (int) $data['customer_id'], 'customer_id');
        $store = $this->requireUserStore($user);

        return $this->presentDraft($this->buildDraft($user, $customer, $store, $data), $customer);
    }

    /**
     * إنشاء مسودة فاتورة (مع منع التكرار عند إعادة الإرسال بنفس المعرّف)
     *
     * @return array{sale: Sale, created: bool}
     */
    public function create(User $user, SalesRepresentative $rep, array $data): array
    {
        $existing = $this->findExistingByUuid($user, $rep, (string) $data['uuid']);
        if ($existing) {
            return ['sale' => $existing, 'created' => false];
        }

        try {
            return DB::transaction(function () use ($user, $rep, $data) {
                $customer = $this->resolveRepCustomer($rep, (int) $data['customer_id'], 'customer_id');
                $store = $this->requireUserStore($user);
                $draft = $this->buildDraft($user, $customer, $store, $data);

                $payload = array_merge($this->buildSalePayload($user, $rep, $customer, $store, $draft, $data), [
                    'uuid'         => $data['uuid'],
                    'invoice_type' => 'sale',
                    'status'       => Sale::STATUS_DRAFT,
                    'source'       => Sale::SOURCE_REP_APP,
                    'invoice_date' => now()->format('Y-m-d H:i:s'),
                ]);

                $sale = $this->saleService->createSale($payload, (int) $user->id);

                return ['sale' => $sale, 'created' => true];
            });
        } catch (UniqueConstraintViolationException $e) {
            // طلبان متزامنان بنفس المعرّف: تُعاد الفاتورة التي حُفظت أولاً
            $existing = $this->findExistingByUuid($user, $rep, (string) $data['uuid']);
            if ($existing) {
                return ['sale' => $existing, 'created' => false];
            }

            throw $e;
        }
    }

    /**
     * تعديل مسودة الفاتورة قبل اعتمادها (العميل ثابت، وتُعاد الأسعار من قائمة العميل الحالية)
     */
    public function update(User $user, SalesRepresentative $rep, Sale $sale, array $data): Sale
    {
        return DB::transaction(function () use ($user, $rep, $sale, $data) {
            /** @var Sale $locked */
            $locked = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if (!$locked->isDraft()) {
                throw ValidationException::withMessages(['status' => ['تم اعتماد هذه الفاتورة ولا يمكن تعديلها من التطبيق.']]);
            }

            $customer = $this->resolveRepCustomer($rep, (int) $locked->customer_id, 'customer_id');
            $store = $this->requireUserStore($user);
            $draft = $this->buildDraft($user, $customer, $store, $data);

            $payload = array_merge($this->buildSalePayload($user, $rep, $customer, $store, $draft, $data), [
                'invoice_type' => 'sale',
                'status'       => Sale::STATUS_DRAFT,
            ]);

            return $this->saleService->updateSale($locked, $payload, (int) $user->id);
        });
    }

    /**
     * حذف مسودة الفاتورة قبل اعتمادها
     */
    public function delete(Sale $sale): void
    {
        if (!$sale->isDraft()) {
            throw ValidationException::withMessages(['status' => ['تم اعتماد هذه الفاتورة ولا يمكن حذفها من التطبيق.']]);
        }

        $this->saleService->deleteSale($sale);
    }

    /**
     * بناء سطور الطلب في الخادم: التحقق من الوحدات، والتسعير، وتجميع الرصيد المطلوب لكل صنف
     *
     * @return array{lines: array<int, array<string, mixed>>, subtotal: float, warnings: array<int, string>}
     */
    protected function buildDraft(User $user, Customer $customer, Store $store, array $data): array
    {
        $rows = array_values((array) ($data['items'] ?? []));
        $items = $this->loadItems(array_map(fn ($row) => (int) $row['item_id'], $rows), (int) $store->id);
        $priceListId = $customer->price_list_id ? (int) $customer->price_list_id : null;
        $stockControl = (bool) $user->stock_control;

        $lines = [];
        $requiredBaseByItem = [];
        $subtotal = 0.0;

        foreach ($rows as $index => $row) {
            /** @var Item|null $item */
            $item = $items->get((int) $row['item_id']);
            if (!$item || !$item->is_active) {
                throw ValidationException::withMessages(["items.{$index}.item_id" => ['هذا الصنف غير متاح للبيع حالياً.']]);
            }

            $itemUnit = $this->allowedUnits($item, $store)->first(fn (ItemUnit $u) => (int) $u->id === (int) $row['item_unit_id']);
            if (!$itemUnit) {
                throw ValidationException::withMessages(["items.{$index}.item_unit_id" => ['الوحدة المختارة غير متاحة لهذا الصنف في مخزنك.']]);
            }

            $quantity = round((float) $row['quantity'], 4);
            $unitPrice = $this->priceResolver->resolveForUser($itemUnit, $user, $priceListId);
            $lineTotal = round($quantity * $unitPrice, 2);
            $factor = (float) ($itemUnit->conversion_factor > 0 ? $itemUnit->conversion_factor : 1.0);

            $requiredBaseByItem[$item->id] = round(($requiredBaseByItem[$item->id] ?? 0.0) + ($quantity * $factor), 4);
            $subtotal = round($subtotal + $lineTotal, 2);

            $lines[] = [
                'index'        => $index,
                'item'         => $item,
                'item_unit'    => $itemUnit,
                'item_id'      => (int) $item->id,
                'item_unit_id' => (int) $itemUnit->id,
                'quantity'     => $quantity,
                'unit_price'   => $unitPrice,
                'line_total'   => $lineTotal,
            ];
        }

        $warnings = [];
        $shortItemIds = [];

        foreach ($lines as $line) {
            /** @var Item $item */
            $item = $line['item'];

            if ($line['unit_price'] <= 0) {
                $warnings[] = "الصنف ({$item->name}) بدون سعر بيع؛ سيحدده مسؤول المبيعات عند الاعتماد.";
            }

            if (isset($shortItemIds[$item->id])) {
                continue;
            }

            $available = $this->sellableBaseQuantity($item);
            $required = $requiredBaseByItem[$item->id];
            if ($available === null || $available + self::QTY_EPSILON >= $required) {
                continue;
            }

            $shortItemIds[$item->id] = true;
            $availableLabel = $this->unitPolicy->formatErrorStockLabel($store, $item, max(0.0, $available));

            if ($stockControl) {
                throw ValidationException::withMessages([
                    "items.{$line['index']}.quantity" => ["الكمية المطلوبة من ({$item->name}) أكبر من المتوفر في المخزن ({$availableLabel})."],
                ]);
            }

            $warnings[] = "نقص رصيد للصنف ({$item->name}): المتوفر {$availableLabel}.";
        }

        $paymentType = (string) ($data['payment_type'] ?? 'credit');
        $creditLimit = (float) ($customer->credit_limit ?? 0);
        $projected = round((float) ($customer->current_balance ?? 0) + $subtotal, 2);
        if ($paymentType === 'credit' && $creditLimit > 0 && $projected > $creditLimit) {
            $warnings[] = 'العميل سيتجاوز حد الائتمان (' . number_format($creditLimit, 2) . ')؛ الرصيد المتوقع ' . number_format($projected, 2) . '.';
        }

        return [
            'lines'    => $lines,
            'subtotal' => $subtotal,
            'warnings' => $warnings,
        ];
    }

    /**
     * عرض نتيجة المعاينة للجوال
     *
     * @param  array{lines: array<int, array<string, mixed>>, subtotal: float, warnings: array<int, string>}  $draft
     * @return array<string, mixed>
     */
    protected function presentDraft(array $draft, Customer $customer): array
    {
        return [
            'customer' => ['id' => (int) $customer->id, 'name' => (string) $customer->name],
            'lines'    => array_map(fn (array $line) => [
                'item_id'      => $line['item_id'],
                'item_unit_id' => $line['item_unit_id'],
                'item_name'    => (string) $line['item']->name,
                'unit_name'    => (string) ($line['item_unit']->unit?->name ?? 'وحدة'),
                'quantity'     => $line['quantity'],
                'unit_price'   => $line['unit_price'],
                'line_total'   => $line['line_total'],
            ], $draft['lines']),
            'subtotal'    => $draft['subtotal'],
            'grand_total' => $draft['subtotal'],
            'warnings'    => array_values($draft['warnings']),
        ];
    }

    /**
     * حمولة الفاتورة المرسلة إلى خدمة المبيعات (بدون خصومات: الخصم من صلاحية مسؤول المبيعات)
     *
     * @return array<string, mixed>
     */
    protected function buildSalePayload(User $user, SalesRepresentative $rep, Customer $customer, Store $store, array $draft, array $data): array
    {
        $paymentType = (string) $data['payment_type'];
        $treasuryId = $user->scopedTreasuryId();

        if ($paymentType === 'cash' && $treasuryId === null) {
            throw ValidationException::withMessages(['payment_type' => ['لم تُحدَّد خزينة لحسابك لاستلام النقد. أرسل الطلب آجلاً أو تواصل مع مدير النظام.']]);
        }

        $costCenterId = $user->resolveDefaultCostCenterId();
        if ($costCenterId === null && CostCenter::hasActiveLeafCenters()) {
            throw ValidationException::withMessages(['cost_center_id' => ['حسابك غير مربوط بمركز تكلفة. تواصل مع مدير النظام.']]);
        }

        $notes = trim((string) ($data['notes'] ?? ''));

        return [
            'store_id'                => (int) $store->id,
            'cost_center_id'          => $costCenterId,
            'customer_id'             => (int) $customer->id,
            'sales_representative_id' => (int) $rep->id,
            'payment_type'            => $paymentType,
            'treasury_id'             => $paymentType === 'cash' ? $treasuryId : null,
            'bank_id'                 => null,
            'subtotal'                => $draft['subtotal'],
            'discount_amount'         => 0.00,
            'tax_amount'              => 0.00,
            'grand_total'             => $draft['subtotal'],
            'notes'                   => $notes !== '' ? $notes : null,
            'items'                   => array_map(fn (array $line) => [
                'item_id'         => $line['item_id'],
                'item_unit_id'    => $line['item_unit_id'],
                'quantity'        => $line['quantity'],
                'unit_price'      => $line['unit_price'],
                'price_type'      => 'default',
                'subtotal'        => $line['line_total'],
                'discount_amount' => 0.00,
                'grand_total'     => $line['line_total'],
            ], $draft['lines']),
        ];
    }

    /**
     * وصف الصنف في كتالوج المندوب
     *
     * @return array<string, mixed>
     */
    protected function describeItem(Item $item, Store $store, User $user, ?int $priceListId): array
    {
        $units = $this->allowedUnits($item, $store);
        $defaultUnit = $this->defaultUnit($item, $store, $units);
        $sellable = $this->sellableBaseQuantity($item);

        return [
            'id'               => (int) $item->id,
            'name'             => (string) $item->name,
            'category_name'    => $item->category?->name,
            'tracks_stock'     => $sellable !== null,
            'sellable_stock'   => $sellable,
            'stock_label'      => $sellable !== null ? $this->unitPolicy->formatErrorStockLabel($store, $item, max(0.0, $sellable)) : null,
            'nearest_expiry'   => $this->nearestExpiry($item),
            'default_unit_id'  => $defaultUnit?->id,
            'units'            => $units->map(function (ItemUnit $unit) use ($user, $priceListId, $sellable) {
                $factor = (float) ($unit->conversion_factor > 0 ? $unit->conversion_factor : 1.0);

                return [
                    'id'                => (int) $unit->id,
                    'unit_name'         => (string) ($unit->unit?->name ?? 'وحدة'),
                    'conversion_factor' => $factor,
                    'price'             => $this->priceResolver->resolveForUser($unit, $user, $priceListId),
                    'available'         => $sellable !== null ? round(max(0.0, $sellable) / $factor, 2) : null,
                ];
            })->values()->all(),
        ];
    }

    /**
     * تحميل الأصناف المطلوبة بعلاقات التسعير والرصيد الخاصة بمخزن المندوب
     *
     * @param  array<int, int>  $itemIds
     * @return EloquentCollection<int, Item>
     */
    protected function loadItems(array $itemIds, int $storeId): EloquentCollection
    {
        $relations = [
            'baseUnit',
            'units.unit',
            'units.prices',
            'stocks' => fn ($q) => $q->where('store_id', $storeId),
        ];

        if ((bool) Setting::get('inventory_enable_batches', false)) {
            $relations['batches'] = fn ($q) => $q->where('store_id', $storeId)
                ->where('is_active', true)
                ->where('current_quantity', '>', self::QTY_EPSILON);
        }

        return Item::query()
            ->with($relations)
            ->whereIn('id', array_unique($itemIds))
            ->get()
            ->keyBy('id');
    }

    /**
     * الوحدات المسموح البيع بها في مخزن المندوب (مخازن الجملة تقتصر على وحدات الجملة)
     *
     * @return Collection<int, ItemUnit>
     */
    protected function allowedUnits(Item $item, Store $store): Collection
    {
        if ($store->wholesale_only && $item->item_type !== 'service') {
            return collect($this->unitPolicy->resolveAllowedWholesaleUnits($item))->values();
        }

        return $item->units->values();
    }

    /**
     * الوحدة الافتراضية: أكبر وحدة في المخازن التي تعمل بها، وإلا الوحدة الأساسية
     *
     * @param  Collection<int, ItemUnit>  $units
     */
    protected function defaultUnit(Item $item, Store $store, Collection $units): ?ItemUnit
    {
        if ($store->prefersLargestUnit() && $item->item_type !== 'service') {
            return $this->unitPolicy->resolveWholesaleUnit($item);
        }

        return $units->first(fn (ItemUnit $u) => (int) $u->unit_id === (int) $item->base_unit_id || (float) $u->conversion_factor === 1.0)
            ?? $units->first();
    }

    /**
     * الرصيد القابل للبيع بالوحدة الأساسية في مخزن المندوب (null للخدمات والأصناف التجميعية التي لا تُتابع برصيد مباشر)
     * يتطلب تحميل stocks و batches مقيدة بالمخزن مسبقاً.
     */
    protected function sellableBaseQuantity(Item $item): ?float
    {
        if ($item->item_type === 'service' || (bool) $item->is_composite) {
            return null;
        }

        if ($item->usesBatchTracking() && $item->relationLoaded('batches')) {
            $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);

            return round((float) $item->batches
                ->filter(fn ($batch) => $batch->is_active
                    && (float) $batch->current_quantity > self::QTY_EPSILON
                    && (!$blockExpired || !$batch->isExpired()))
                ->sum('current_quantity'), 4);
        }

        return round((float) ($item->stocks->first()?->current_quantity ?? 0), 4);
    }

    /**
     * أقرب تاريخ انتهاء لتشغيلة صالحة متاحة في مخزن المندوب
     */
    protected function nearestExpiry(Item $item): ?string
    {
        if (!$item->usesBatchTracking() || !$item->relationLoaded('batches')) {
            return null;
        }

        $nearest = $item->batches
            ->filter(fn ($batch) => $batch->expiry_date !== null && !$batch->isExpired() && (float) $batch->current_quantity > self::QTY_EPSILON)
            ->sortBy('expiry_date')
            ->first();

        return $nearest?->expiry_date?->format('Y-m-d');
    }

    /**
     * التحقق من أن العميل مسند للمندوب نفسه
     */
    protected function resolveRepCustomer(SalesRepresentative $rep, int $customerId, string $field): Customer
    {
        $customer = Customer::query()->whereKey($customerId)->first();

        if (!$customer || (int) $customer->sales_representative_id !== (int) $rep->id) {
            throw ValidationException::withMessages([$field => ['هذا العميل غير مسند إليك.']]);
        }

        return $customer;
    }

    protected function findUserStore(User $user): ?Store
    {
        $storeId = $user->scopedStoreId();
        if ($storeId === null) {
            return null;
        }

        return Store::query()->whereKey($storeId)->where('is_active', true)->first();
    }

    protected function requireUserStore(User $user): Store
    {
        $store = $this->findUserStore($user);
        if (!$store) {
            throw ValidationException::withMessages([
                'store_id' => ['لم يُحدَّد مخزن نشط لحسابك. تواصل مع مدير النظام لتتمكن من إرسال الطلبات.'],
            ]);
        }

        return $store;
    }

    /**
     * البحث عن فاتورة سبق حفظها بنفس معرّف الطلب لنفس المندوب والمستخدم
     */
    protected function findExistingByUuid(User $user, SalesRepresentative $rep, string $uuid): ?Sale
    {
        $existing = Sale::withTrashed()->where('uuid', $uuid)->first();
        if (!$existing) {
            return null;
        }

        if ((int) $existing->sales_representative_id !== (int) $rep->id || (int) $existing->user_id !== (int) $user->id) {
            throw ValidationException::withMessages(['uuid' => ['معرّف الطلب مستخدم مسبقاً.']]);
        }

        return $existing->load($this->saleRelations());
    }

    /**
     * العلاقات اللازمة لعرض الفاتورة في التطبيق
     *
     * @return array<int, string>
     */
    public function saleRelations(): array
    {
        return ['customer:id,name,phone', 'items.item:id,name', 'items.itemUnit.unit'];
    }
}
