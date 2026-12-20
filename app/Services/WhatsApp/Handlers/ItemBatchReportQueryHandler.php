<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\Setting;
use App\Models\User;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppCatalogMatcherService;
use App\Services\WhatsApp\WhatsAppCostCenterResolverService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Throwable;

class ItemBatchReportQueryHandler implements QueryHandlerInterface
{
    protected WhatsAppCatalogMatcherService $matcher;
    protected WhatsAppUserResolverService $userResolver;
    protected WhatsAppMessageFormatter $fmt;
    protected WhatsAppCostCenterResolverService $costCenters;

    public function __construct(
        ?WhatsAppCatalogMatcherService $matcher = null,
        ?WhatsAppUserResolverService $userResolver = null,
        ?WhatsAppMessageFormatter $fmt = null,
        ?WhatsAppCostCenterResolverService $costCenters = null
    ) {
        $this->matcher      = $matcher ?? app(WhatsAppCatalogMatcherService::class);
        $this->userResolver = $userResolver ?? app(WhatsAppUserResolverService::class);
        $this->fmt          = $fmt ?? app(WhatsAppMessageFormatter::class);
        $this->costCenters  = $costCenters ?? app(WhatsAppCostCenterResolverService::class);
    }

    public function getIntentName(): string
    {
        return 'batch_report';
    }

    public function getDescription(): string
    {
        return 'تقرير تشغيلات (باتشات) الأصناف وتواريخ الصلاحية مرتبة حسب الأقرب انتهاءً.';
    }

    public function handle(array $parsedIntent): string
    {
        if (!(bool) Setting::get('inventory_enable_batches', false)) {
            return "ℹ️ نظام التشغيلات (الباتشات) وتواريخ الصلاحية غير مفعّل حالياً في الإعدادات.";
        }

        /** @var User|null $user */
        $user        = $parsedIntent['user'] ?? null;
        $batchNumber = trim((string) ($parsedIntent['batch_number'] ?? ''));
        $itemName    = trim((string) ($parsedIntent['item_name'] ?? $parsedIntent['search'] ?? ''));
        $altName     = isset($parsedIntent['alt_name']) ? trim((string) $parsedIntent['alt_name']) : null;
        $batchFilter = strtolower(trim((string) ($parsedIntent['batch_filter'] ?? 'all')));
        $warningDays = $this->resolveWarningDays($parsedIntent['warning_days'] ?? null);

        $storeIds   = $user?->store_id ? [(int) $user->store_id] : [];
        $scopeLabel = $user?->store?->name;

        if (empty($storeIds)) {
            $rawCenter = $parsedIntent['cost_center'] ?? $parsedIntent['branch'] ?? null;
            $resolved  = $this->costCenters->resolve(is_string($rawCenter) ? $rawCenter : null);

            if ($resolved['not_found'] && $resolved['query'] !== null) {
                return $this->costCenters->notFoundMessage($resolved['query']);
            }

            if (!empty($resolved['ids'])) {
                $scopeLabel = $resolved['cost_center']?->name;
                $storeIds   = $this->costCenters->resolveStoreIds($resolved['ids']);
                if (empty($storeIds)) {
                    return "ℹ️ لا توجد مخازن مرتبطة بمركز التكلفة ({$scopeLabel}) حالياً.";
                }
            }
        }

        try {
            if ($batchNumber !== '') {
                return $this->handleBatchNumberLookup($batchNumber, $user, $warningDays, $storeIds);
            }

            if ($itemName !== '') {
                return $this->handleItemBatchesReport($itemName, $altName, $batchFilter, $user, $warningDays, $storeIds, $scopeLabel);
            }

            if (
                $user !== null
                && $this->userResolver->isRestrictedToOwnRepresentative($user)
                && !Gate::forUser($user)->allows('batch.view')
                && !Gate::forUser($user)->allows('report.inventory')
            ) {
                return "ℹ️ يمكنك الاستعلام عن التشغيلات المتاحة عبر:\n"
                    . '• ' . $this->fmt->code('باتشات [اسم الصنف]') . "\n"
                    . '• ' . $this->fmt->code('باتش [رقم التشغيلة]');
            }

            return $this->handleExpiryRadar($batchFilter, $user, $warningDays, $storeIds, $scopeLabel);
        } catch (Throwable $e) {
            Log::error('ItemBatchReportQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج تقرير التشغيلات والصلاحيات حالياً، يرجى المحاولة لاحقاً.';
        }
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    protected function handleBatchNumberLookup(string $rawBatchNumber, ?User $user, int $warningDays, array $storeIds): string
    {
        $normalized   = ItemBatch::normalizeBatchNumber($rawBatchNumber);
        $today        = Carbon::today()->toDateString();
        $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);
        $canViewCosts = $this->userResolver->canViewFinancialCosts($user);
        $isRepOnly    = $this->userResolver->isRestrictedToOwnRepresentative($user);

        $query = ItemBatch::query()
            ->whereHas('item')
            ->with(['item.baseUnit', 'item.units.unit', 'store', 'supplier'])
            ->where('batch_number', 'like', "%{$normalized}%")
            ->when(!empty($storeIds), fn ($q) => $q->whereIn('store_id', $storeIds));

        if ($isRepOnly) {
            $query->where('is_active', true)->where('current_quantity', '>', 0.0001);
            if ($blockExpired) {
                $query->whereDate('expiry_date', '>=', $today);
            }
        }

        $batches = $query
            ->orderByDesc('current_quantity')
            ->fefoOrder()
            ->limit(8)
            ->get();

        if ($batches->isEmpty()) {
            return '❌ لم يتم العثور على تشغيلة مطابقة للرقم: ' . $this->fmt->code($normalized);
        }

        $batchCards = [];

        foreach ($batches as $batch) {
            /** @var ItemBatch $batch */
            $item       = $batch->item;
            $qty        = (float) $batch->current_quantity;
            $breakdown  = $item ? $this->calculateUnitBreakdown($item, $qty) : $this->fmt->qty($qty);
            $expiryDate = $batch->expiry_date ? $batch->expiry_date->format('Y/m/d') : '-';
            $badge      = $this->resolveBatchStatusBadge($batch, $warningDays, $today);

            $lines = [
                '▫️ ' . $this->fmt->bold((string) $item->name),
                'الباتش: ' . $this->fmt->code((string) $batch->batch_number),
                'المتوفر: ' . $this->fmt->bold($breakdown),
                "الصلاحية: {$expiryDate} · {$badge}",
                'المخزن: ' . ($batch->store?->name ?? 'المخزن'),
            ];

            if (!$isRepOnly && $batch->supplier) {
                $lines[] = "المورد: {$batch->supplier->name}";
            }

            if ($canViewCosts && (float) $batch->unit_cost > 0) {
                $totalCost = round($qty * (float) $batch->unit_cost, 2);
                $lines[]   = 'التكلفة: ' . $this->fmt->money((float) $batch->unit_cost) . '/وحدة';
                $lines[]   = 'القيمة: ' . $this->fmt->bold($this->fmt->money($totalCost));
            }

            $batchCards[] = implode("\n", $lines);
        }

        return $this->fmt->card([
            $this->fmt->header('🏷️', 'تقرير التشغيلة', $normalized),
            $this->fmt->itemList($batchCards),
        ]);
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    protected function handleItemBatchesReport(
        string $itemName,
        ?string $altName,
        string $batchFilter,
        ?User $user,
        int $warningDays,
        array $storeIds,
        ?string $scopeLabel
    ): string {
        $normalizedSearch = $this->normalizeArabic($itemName);
        $today            = Carbon::today()->toDateString();
        $warningLimit     = Carbon::today()->addDays($warningDays)->toDateString();
        $blockExpired     = (bool) Setting::get('inventory_block_expired_sale', true);
        $canViewCosts     = $this->userResolver->canViewFinancialCosts($user);
        $isRepOnly        = $this->userResolver->isRestrictedToOwnRepresentative($user);

        $items = Item::query()
            ->with(['baseUnit', 'units.unit'])
            ->where('is_active', true)
            ->where(function ($q) use ($itemName, $normalizedSearch): void {
                $q->where('name', 'like', "%{$itemName}%")
                    ->orWhereRaw(
                        "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                        ["%{$normalizedSearch}%"]
                    )
                    ->orWhereHas('barcodes', fn ($bQ) => $bQ->where('barcode', 'like', "%{$itemName}%"));
            })
            ->orderByRaw('CASE WHEN name = ? THEN 1 WHEN name LIKE ? THEN 2 ELSE 3 END', [$itemName, "{$itemName}%"])
            ->limit(3)
            ->get();

        if ($items->isEmpty()) {
            $items = $this->matcher->searchItems($itemName, $altName, 3, ['baseUnit', 'units.unit']);
        }

        if ($items->isEmpty()) {
            return $this->fmt->joinSections([
                '❌ لم نجد صنفاً فعّالاً يطابق: ' . $this->fmt->bold($itemName),
                'جرّب جزءاً من الاسم أو البحث برقم الباتش مباشرة.',
            ]);
        }

        $subtitle = $scopeLabel !== null ? "{$itemName} · {$scopeLabel}" : $itemName;
        $sections = [$this->fmt->header('📦', 'تشغيلات الصنف', $subtitle)];

        foreach ($items as $item) {
            /** @var Item $item */
            $lines = [$this->fmt->bold((string) $item->name)];

            if (!$item->usesBatchTracking()) {
                $lines[]    = 'ℹ️ هذا الصنف غير خاضع لتتبع الباتشات.';
                $sections[] = implode("\n", $lines);
                continue;
            }

            $batchQuery = ItemBatch::query()
                ->with(['store', 'supplier'])
                ->where('item_id', $item->id)
                ->where('current_quantity', '>', 0.0001)
                ->when(!empty($storeIds), fn ($q) => $q->whereIn('store_id', $storeIds));

            if ($isRepOnly) {
                $batchQuery->where('is_active', true);
                if ($blockExpired) {
                    $batchQuery->whereDate('expiry_date', '>=', $today);
                }
            } else {
                if ($batchFilter === 'expired') {
                    $batchQuery->whereDate('expiry_date', '<', $today);
                } elseif ($batchFilter === 'expiring_soon') {
                    $batchQuery->whereDate('expiry_date', '>=', $today)
                        ->whereDate('expiry_date', '<=', $warningLimit);
                } elseif ($batchFilter === 'available') {
                    $batchQuery->where('is_active', true);
                    if ($blockExpired) {
                        $batchQuery->whereDate('expiry_date', '>=', $today);
                    }
                }
            }

            $batches = $batchQuery->fefoOrder()->get();

            if ($batches->isEmpty()) {
                $lines[]    = 'لا توجد تشغيلات متوفرة حالياً لهذا الصنف.';
                $sections[] = implode("\n", $lines);
                continue;
            }

            $totalQty    = (float) $batches->sum('current_quantity');
            $sellableQty = (float) $batches
                ->filter(fn (ItemBatch $b): bool => $b->is_active && (!$blockExpired || !$b->isExpired($today)))
                ->sum('current_quantity');
            $expiredQty  = (float) $batches
                ->filter(fn (ItemBatch $b): bool => $b->isExpired($today))
                ->sum('current_quantity');

            $lines[] = 'الإجمالي: ' . $this->fmt->bold($this->calculateUnitBreakdown($item, $totalQty)) . " ({$batches->count()} تشغيلة)";

            if (!$isRepOnly && ($expiredQty > 0.0001 || abs($sellableQty - $totalQty) > 0.0001)) {
                $lines[] = 'صالح للبيع: ' . $this->fmt->bold($this->calculateUnitBreakdown($item, $sellableQty));
                if ($expiredQty > 0.0001) {
                    $lines[] = 'منتهي: ' . $this->calculateUnitBreakdown($item, $expiredQty) . ' 🔴';
                }
            }

            $showStore      = empty($storeIds) && $batches->pluck('store_id')->unique()->count() > 1;
            $visibleBatches = $batches->take(8);

            foreach ($visibleBatches as $idx => $batch) {
                /** @var ItemBatch $batch */
                $qtyText    = $this->calculateUnitBreakdown($item, (float) $batch->current_quantity);
                $expiryDate = $batch->expiry_date ? $batch->expiry_date->format('Y/m/d') : '-';
                $badge      = $this->resolveBatchStatusBadge($batch, $warningDays, $today);

                $meta = "{$expiryDate} · {$badge}";
                if ($showStore) {
                    $meta .= ' · ' . ($batch->store?->name ?? 'المخزن');
                }

                $num     = $idx + 1;
                $lines[] = "{$num}. " . $this->fmt->code((string) $batch->batch_number) . ' — ' . $this->fmt->bold($qtyText);
                $lines[] = $meta;

                if ($canViewCosts && (float) $batch->unit_cost > 0) {
                    $lineCost = round((float) $batch->current_quantity * (float) $batch->unit_cost, 2);
                    $lines[]  = 'تكلفة: ' . $this->fmt->money($lineCost);
                }
            }

            $extra = $batches->count() - $visibleBatches->count();
            if ($extra > 0) {
                $lines[] = $this->fmt->italic("(+{$extra} تشغيلات إضافية في النظام)");
            }

            $sections[] = implode("\n", $lines);
        }

        return $this->fmt->card([
            $this->fmt->header('📦', 'تشغيلات الصنف', $subtitle),
            $this->fmt->itemList(array_slice($sections, 1)),
        ]);
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    protected function handleExpiryRadar(
        string $batchFilter,
        ?User $user,
        int $warningDays,
        array $storeIds,
        ?string $scopeLabel
    ): string {
        $today        = Carbon::today()->toDateString();
        $warningLimit = Carbon::today()->addDays($warningDays)->toDateString();
        $canViewCosts = $this->userResolver->canViewFinancialCosts($user);

        $baseQuery = ItemBatch::query()
            ->whereHas('item')
            ->where('current_quantity', '>', 0.0001)
            ->when(!empty($storeIds), fn ($q) => $q->whereIn('store_id', $storeIds));

        $expiredStats = (clone $baseQuery)
            ->whereDate('expiry_date', '<', $today)
            ->selectRaw('COUNT(*) as total_batches, COALESCE(SUM(current_quantity), 0) as total_qty, COALESCE(SUM(current_quantity * unit_cost), 0) as total_cost')
            ->first();

        $expiringStats = (clone $baseQuery)
            ->whereDate('expiry_date', '>=', $today)
            ->whereDate('expiry_date', '<=', $warningLimit)
            ->selectRaw('COUNT(*) as total_batches, COALESCE(SUM(current_quantity), 0) as total_qty, COALESCE(SUM(current_quantity * unit_cost), 0) as total_cost')
            ->first();

        $expiredCount  = (int) ($expiredStats->total_batches ?? 0);
        $expiringCount = (int) ($expiringStats->total_batches ?? 0);
        $listQuery     = (clone $baseQuery)->with(['item.baseUnit', 'store']);

        [$emoji, $title] = match ($batchFilter) {
            'expired'       => ['🔴', 'الباتشات منتهية الصلاحية'],
            'expiring_soon' => ['⏳', "قريب الانتهاء (خلال {$warningDays} يوم)"],
            default         => ['📅', "رادار الصلاحيات (خلال {$warningDays} يوم)"],
        };

        if ($batchFilter === 'expired') {
            $listQuery->whereDate('expiry_date', '<', $today);
        } elseif ($batchFilter === 'expiring_soon') {
            $listQuery->whereDate('expiry_date', '>=', $today)
                ->whereDate('expiry_date', '<=', $warningLimit);
        } else {
            $listQuery->whereDate('expiry_date', '<=', $warningLimit);
        }

        $totalFiltered = (clone $listQuery)->count();
        $batches       = $listQuery->fefoOrder()->limit(12)->get();

        if ($batches->isEmpty()) {
            return match ($batchFilter) {
                'expired'       => '✅ لا توجد تشغيلات منتهية الصلاحية بها رصيد حالياً.',
                'expiring_soon' => "✅ لا توجد تشغيلات تنتهي خلال {$warningDays} يوم قادمة.",
                default         => "✅ لا توجد تشغيلات منتهية أو قريبة من الانتهاء خلال {$warningDays} يوم.",
            };
        }

        $summaryLines = [];
        if ($batchFilter !== 'expiring_soon') {
            $line = "منتهي: {$expiredCount} تشغيلة (" . $this->fmt->qty((float) ($expiredStats->total_qty ?? 0)) . ')';
            if ($canViewCosts && (float) ($expiredStats->total_cost ?? 0) > 0) {
                $line .= "\nالتكلفة: " . $this->fmt->bold($this->fmt->money((float) $expiredStats->total_cost));
            }
            $summaryLines[] = $line;
        }

        if ($batchFilter !== 'expired') {
            $line = "خلال {$warningDays} يوم: {$expiringCount} تشغيلة (" . $this->fmt->qty((float) ($expiringStats->total_qty ?? 0)) . ')';
            if ($canViewCosts && (float) ($expiringStats->total_cost ?? 0) > 0) {
                $line .= "\nالتكلفة: " . $this->fmt->bold($this->fmt->money((float) $expiringStats->total_cost));
            }
            $summaryLines[] = $line;
        }

        $showStore = empty($storeIds) && $batches->pluck('store_id')->unique()->count() > 1;
        $listLines = [];

        foreach ($batches as $index => $batch) {
            /** @var ItemBatch $batch */
            $itemName   = $batch->item?->name ?? 'صنف غير محدد';
            $baseUnit   = $batch->item?->baseUnit?->name ?? 'وحدة';
            $qtyText    = $this->fmt->qty((float) $batch->current_quantity) . " {$baseUnit}";
            $expiryDate = $batch->expiry_date ? $batch->expiry_date->format('Y/m/d') : '-';
            $badge      = $this->resolveBatchStatusBadge($batch, $warningDays, $today);

            $details = [
                $this->fmt->code((string) $batch->batch_number) . ' — ' . $this->fmt->bold($qtyText),
                "{$expiryDate} · {$badge}" . ($showStore ? ' · ' . ($batch->store?->name ?? 'المخزن') : ''),
            ];

            $listLines[] = $this->fmt->numbered($index + 1, $itemName, $details);
        }

        $footer = null;
        $remaining = $totalFiltered - $batches->count();
        if ($remaining > 0) {
            $footer = "توجد {$remaining} تشغيلات أخرى.\nللتفاصيل أرسل: " . $this->fmt->code('باتشات [اسم الصنف]') . ' أو ' . $this->fmt->code('الباتشات المنتهية');
        }

        return $this->fmt->card([
            $this->fmt->header($emoji, $title, $scopeLabel),
            implode("\n", $summaryLines),
            $this->fmt->itemList($listLines),
            $footer,
        ]);
    }

    protected function resolveBatchStatusBadge(ItemBatch $batch, int $warningDays, string $today): string
    {
        if (!$batch->is_active) {
            return 'موقوف ⛔';
        }

        $daysLeft = $batch->daysUntilExpiry($today);
        if ($daysLeft < 0) {
            return 'منتهي منذ ' . abs($daysLeft) . ' يوم 🔴';
        }

        if ($daysLeft === 0) {
            return 'ينتهي اليوم ⏳';
        }

        if ($daysLeft <= $warningDays) {
            return "باقي {$daysLeft} يوم ⏳";
        }

        return 'صالح ✅';
    }

    protected function resolveWarningDays(mixed $raw): int
    {
        if (is_numeric($raw) && (int) $raw > 0) {
            return max(1, min(730, (int) $raw));
        }

        return max(1, (int) Setting::get('inventory_expiry_warning_days', 90));
    }

    protected function calculateUnitBreakdown(Item $item, float $baseQty): string
    {
        $baseUnitName = $item->baseUnit?->name ?? 'وحدة';

        if (abs($baseQty) < 0.0001) {
            return "0 {$baseUnitName}";
        }

        $units = $item->relationLoaded('units')
            ? $item->units
                ->filter(fn ($u): bool => (float) $u->conversion_factor > 1)
                ->sortByDesc(fn ($u): float => (float) $u->conversion_factor)
            : collect();

        if ($units->isEmpty()) {
            return $this->fmt->qty($baseQty) . " {$baseUnitName}";
        }

        $remainingQty = abs($baseQty);
        $parts        = [];

        foreach ($units as $itemUnit) {
            $factor   = (float) $itemUnit->conversion_factor;
            $unitName = $itemUnit->unit?->name ?? 'وحدة';

            if ($remainingQty >= $factor) {
                $unitQty      = (int) floor($remainingQty / $factor);
                $remainingQty = fmod($remainingQty, $factor);
                $parts[]      = $this->fmt->qty($unitQty) . " {$unitName}";
            }
        }

        if ($remainingQty > 0.0001 || empty($parts)) {
            $parts[] = $this->fmt->qty($remainingQty) . " {$baseUnitName}";
        }

        $result = implode(' و ', $parts);

        return $baseQty < 0 ? "-{$result}" : $result;
    }

    protected function normalizeArabic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }
}
