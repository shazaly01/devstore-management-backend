<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\Setting;
use App\Models\User;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppCatalogMatcherService;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Throwable;

class ItemBatchReportQueryHandler implements QueryHandlerInterface
{
    protected WhatsAppCatalogMatcherService $matcher;
    protected WhatsAppUserResolverService $userResolver;

    public function __construct(
        ?WhatsAppCatalogMatcherService $matcher = null,
        ?WhatsAppUserResolverService $userResolver = null
    ) {
        $this->matcher = $matcher ?? app(WhatsAppCatalogMatcherService::class);
        $this->userResolver = $userResolver ?? app(WhatsAppUserResolverService::class);
    }

    public function getIntentName(): string
    {
        return 'batch_report';
    }

    public function getDescription(): string
    {
        return 'تقرير تشغيلات (باتشات) الأصناف وتواريخ الصلاحية: باتشات صنف معين، البحث برقم باتش، أو رادار الصلاحيات المنتهية والقريبة من الانتهاء.';
    }

    public function handle(array $parsedIntent): string
    {
        if (!(bool) Setting::get('inventory_enable_batches', false)) {
            return "ℹ️ *نظام التشغيلات (الباتشات) وتواريخ الصلاحية غير مفعّل حالياً في إعدادات النظام.*\n"
                . 'يمكن للإدارة تفعيله من شاشة الإعدادات (قسم المخزون).';
        }

        /** @var User|null $user */
        $user = $parsedIntent['user'] ?? null;
        $batchNumber = trim((string) ($parsedIntent['batch_number'] ?? ''));
        $itemName = trim((string) ($parsedIntent['item_name'] ?? $parsedIntent['search'] ?? ''));
        $altName = isset($parsedIntent['alt_name']) ? trim((string) $parsedIntent['alt_name']) : null;
        $batchFilter = strtolower(trim((string) ($parsedIntent['batch_filter'] ?? 'all')));
        $warningDays = $this->resolveWarningDays($parsedIntent['warning_days'] ?? null);

        try {
            if ($batchNumber !== '') {
                return $this->handleBatchNumberLookup($batchNumber, $user, $warningDays);
            }

            if ($itemName !== '') {
                return $this->handleItemBatchesReport($itemName, $altName, $batchFilter, $user, $warningDays);
            }

            if (
                $user !== null
                && $this->userResolver->isRestrictedToOwnRepresentative($user)
                && !Gate::forUser($user)->allows('batch.view')
                && !Gate::forUser($user)->allows('report.inventory')
            ) {
                return "ℹ️ يمكنك الاستعلام عن التشغيلات المتاحة لأي صنف عبر:\n"
                    . "• `باتشات [اسم الصنف]`\n"
                    . "• `باتش [رقم التشغيلة]`";
            }

            return $this->handleExpiryRadar($batchFilter, $user, $warningDays);
        } catch (Throwable $e) {
            Log::error('ItemBatchReportQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج تقرير التشغيلات والصلاحيات حالياً، يرجى المحاولة لاحقاً.';
        }
    }

    /**
     * البحث المباشر برقم التشغيلة (الباتش)
     */
    protected function handleBatchNumberLookup(string $rawBatchNumber, ?User $user, int $warningDays): string
    {
        $normalized = ItemBatch::normalizeBatchNumber($rawBatchNumber);
        $today = Carbon::today()->toDateString();
        $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);
        $canViewCosts = $this->userResolver->canViewFinancialCosts($user);
        $isRepOnly = $this->userResolver->isRestrictedToOwnRepresentative($user);
        $currency = config('app.currency', 'SDG');

        $query = ItemBatch::query()
            ->whereHas('item')
            ->with(['item.baseUnit', 'item.units.unit', 'store', 'supplier'])
            ->where('batch_number', 'like', "%{$normalized}%")
            ->when($user?->store_id, fn ($q) => $q->where('store_id', (int) $user->store_id));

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
            return "❌ *لم يتم العثور على أي تشغيلة (باتش) مطابقة للرقم*: `{$normalized}`.";
        }

        $output = "🏷️ *تقرير التشغيلة (الباتش)*: `{$normalized}`\n";
        $output .= "-----------------------------------\n";

        foreach ($batches as $batch) {
            /** @var ItemBatch $batch */
            $item = $batch->item;
            $qty = (float) $batch->current_quantity;
            $breakdown = $item ? $this->calculateUnitBreakdown($item, $qty) : $this->formatQty($qty);
            $expiryDate = $batch->expiry_date ? $batch->expiry_date->format('Y/m/d') : '-';
            $badge = $this->resolveBatchStatusBadge($batch, $warningDays, $today);

            $output .= "🔹 *{$item->name}*\n";
            $output .= "  ├ رقم الباتش: `{$batch->batch_number}`\n";
            $output .= "  ├ الكمية المتوفرة: *{$breakdown}*\n";
            $output .= "  ├ الصلاحية: 📅 {$expiryDate} ({$badge})\n";
            $output .= "  ├ المخزن: " . ($batch->store?->name ?? 'المخزن الرئيسي') . "\n";

            if (!$isRepOnly && $batch->supplier) {
                $output .= "  ├ المورد: {$batch->supplier->name}\n";
            }

            if ($canViewCosts && (float) $batch->unit_cost > 0) {
                $totalCost = round($qty * (float) $batch->unit_cost, 2);
                $output .= '  └ التكلفة: ' . number_format((float) $batch->unit_cost, 0) . " {$currency}/وحدة (الإجمالي: *" . number_format($totalCost, 0) . " {$currency}*)\n";
            }

            $output .= "\n";
        }

        return trim($output);
    }

    /**
     * تقرير تشغيلات (باتشات) صنف محدد مرتبة حسب FEFO
     */
    protected function handleItemBatchesReport(
        string $itemName,
        ?string $altName,
        string $batchFilter,
        ?User $user,
        int $warningDays
    ): string {
        $normalizedSearch = $this->normalizeArabic($itemName);
        $today = Carbon::today()->toDateString();
        $warningLimit = Carbon::today()->addDays($warningDays)->toDateString();
        $blockExpired = (bool) Setting::get('inventory_block_expired_sale', true);
        $canViewCosts = $this->userResolver->canViewFinancialCosts($user);
        $isRepOnly = $this->userResolver->isRestrictedToOwnRepresentative($user);
        $currency = config('app.currency', 'SDG');

        $items = Item::query()
            ->with(['baseUnit', 'units.unit'])
            ->where('is_active', true)
            ->where(function ($q) use ($itemName, $normalizedSearch): void {
                $q->where('name', 'like', "%{$itemName}%")
                    ->orWhereRaw(
                        "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                        ["%{$normalizedSearch}%"]
                    )
                    ->orWhereHas('barcodes', function ($bQ) use ($itemName): void {
                        $bQ->where('barcode', 'like', "%{$itemName}%");
                    });
            })
            ->orderByRaw('CASE WHEN name = ? THEN 1 WHEN name LIKE ? THEN 2 ELSE 3 END', [$itemName, "{$itemName}%"])
            ->limit(3)
            ->get();

        if ($items->isEmpty()) {
            $items = $this->matcher->searchItems($itemName, $altName, 3, ['baseUnit', 'units.unit']);
        }

        if ($items->isEmpty()) {
            return "❌ *لم نجد أي صنف فعّال يطابق*: \"{$itemName}\".\n💡 جرب كتابة جزء من الاسم أو البحث برقم الباتش مباشرة.";
        }

        $output = "📦 *تقرير التشغيلات (الباتشات) للصنف*: _{$itemName}_\n";
        if ($user?->store?->name) {
            $output .= "🏬 *المخزن*: {$user->store->name}\n";
        }
        $output .= "-----------------------------------\n";

        foreach ($items as $item) {
            /** @var Item $item */
            $output .= "🔹 *{$item->name}*\n";

            if (!$item->usesBatchTracking()) {
                $output .= "  └ ℹ️ هذا الصنف غير خاضع لتتبع الباتشات.\n\n";
                continue;
            }

            $batchQuery = ItemBatch::query()
                ->with(['store', 'supplier'])
                ->where('item_id', $item->id)
                ->where('current_quantity', '>', 0.0001)
                ->when($user?->store_id, fn ($q) => $q->where('store_id', (int) $user->store_id));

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
                $output .= "  └ ⚠️ لا توجد تشغيلات متوفرة حالياً لهذا الصنف.\n\n";
                continue;
            }

            $totalQty = (float) $batches->sum('current_quantity');
            $sellableQty = (float) $batches
                ->filter(fn (ItemBatch $b): bool => $b->is_active && (!$blockExpired || !$b->isExpired($today)))
                ->sum('current_quantity');
            $expiredQty = (float) $batches
                ->filter(fn (ItemBatch $b): bool => $b->isExpired($today))
                ->sum('current_quantity');

            $output .= '  ├ الإجمالي: *' . $this->calculateUnitBreakdown($item, $totalQty) . "* ({$batches->count()} تشغيلة)\n";
            if (!$isRepOnly && ($expiredQty > 0.0001 || abs($sellableQty - $totalQty) > 0.0001)) {
                $output .= '  ├ الصالح للبيع: *' . $this->calculateUnitBreakdown($item, $sellableQty) . '*';
                if ($expiredQty > 0.0001) {
                    $output .= ' | 🔴 منتهي: ' . $this->calculateUnitBreakdown($item, $expiredQty);
                }
                $output .= "\n";
            }

            $showStore = !$user?->store_id && $batches->pluck('store_id')->unique()->count() > 1;
            $visibleBatches = $batches->take(8);

            foreach ($visibleBatches as $batch) {
                /** @var ItemBatch $batch */
                $qtyText = $this->calculateUnitBreakdown($item, (float) $batch->current_quantity);
                $expiryDate = $batch->expiry_date ? $batch->expiry_date->format('Y/m/d') : '-';
                $badge = $this->resolveBatchStatusBadge($batch, $warningDays, $today);
                $storeSuffix = $showStore ? ' [' . ($batch->store?->name ?? 'الرئيسي') . ']' : '';
                $costSuffix = '';

                if ($canViewCosts && (float) $batch->unit_cost > 0) {
                    $lineCost = round((float) $batch->current_quantity * (float) $batch->unit_cost, 2);
                    $costSuffix = ' · تكلفة: ' . number_format($lineCost, 0) . " {$currency}";
                }

                $output .= "  • `{$batch->batch_number}`: *{$qtyText}* · 📅 {$expiryDate} ({$badge}){$storeSuffix}{$costSuffix}\n";
            }

            $extra = $batches->count() - $visibleBatches->count();
            if ($extra > 0) {
                $output .= "  • _(+{$extra} تشغيلات إضافية مسجلة في النظام)_\n";
            }

            $output .= "\n";
        }

        return trim($output);
    }

    /**
     * رادار تنبيهات انتهاء الصلاحية العام (التشغيلات المنتهية والقريبة من الانتهاء مرتبة FEFO)
     */
    protected function handleExpiryRadar(string $batchFilter, ?User $user, int $warningDays): string
    {
        $today = Carbon::today()->toDateString();
        $warningLimit = Carbon::today()->addDays($warningDays)->toDateString();
        $canViewCosts = $this->userResolver->canViewFinancialCosts($user);
        $currency = config('app.currency', 'SDG');

        $baseQuery = ItemBatch::query()
            ->whereHas('item')
            ->where('current_quantity', '>', 0.0001)
            ->when($user?->store_id, fn ($q) => $q->where('store_id', (int) $user->store_id));

        $expiredStats = (clone $baseQuery)
            ->whereDate('expiry_date', '<', $today)
            ->selectRaw('COUNT(*) as total_batches, COALESCE(SUM(current_quantity), 0) as total_qty, COALESCE(SUM(current_quantity * unit_cost), 0) as total_cost')
            ->first();

        $expiringStats = (clone $baseQuery)
            ->whereDate('expiry_date', '>=', $today)
            ->whereDate('expiry_date', '<=', $warningLimit)
            ->selectRaw('COUNT(*) as total_batches, COALESCE(SUM(current_quantity), 0) as total_qty, COALESCE(SUM(current_quantity * unit_cost), 0) as total_cost')
            ->first();

        $expiredCount = (int) ($expiredStats->total_batches ?? 0);
        $expiringCount = (int) ($expiringStats->total_batches ?? 0);

        $listQuery = (clone $baseQuery)->with(['item.baseUnit', 'store']);

        $title = match ($batchFilter) {
            'expired'       => '🔴 *تقرير الباتشات منتهية الصلاحية*',
            'expiring_soon' => "⏳ *تقرير الباتشات القريبة من الانتهاء (خلال {$warningDays} يوم)*",
            default         => "📅 *رادار الصلاحيات والتشغيلات (خلال {$warningDays} يوم)*",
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
        $batches = $listQuery->fefoOrder()->limit(12)->get();

        if ($batches->isEmpty()) {
            $cleanMsg = match ($batchFilter) {
                'expired'       => '✅ *ممتاز!* لا توجد أي تشغيلات منتهية الصلاحية بها رصيد حالياً.',
                'expiring_soon' => "✅ *ممتاز!* لا توجد أي تشغيلات قريبة من انتهاء الصلاحية خلال {$warningDays} يوم قادمة.",
                default         => "✅ *ممتاز!* لا توجد أي تشغيلات منتهية أو قريبة من الانتهاء خلال {$warningDays} يوم قادمة.",
            };

            return $cleanMsg;
        }

        $output = "{$title}\n";
        if ($user?->store?->name) {
            $output .= "🏬 *المخزن*: {$user->store->name}\n";
        }
        $output .= "-----------------------------------\n";

        if ($batchFilter !== 'expiring_soon') {
            $expiredLine = "🔴 *منتهي الصلاحية*: *{$expiredCount}* تشغيلة (كمية: " . $this->formatQty((float) ($expiredStats->total_qty ?? 0)) . ')';
            if ($canViewCosts && (float) ($expiredStats->total_cost ?? 0) > 0) {
                $expiredLine .= ' · التكلفة: *' . number_format((float) $expiredStats->total_cost, 0) . " {$currency}*";
            }
            $output .= "{$expiredLine}\n";
        }

        if ($batchFilter !== 'expired') {
            $expiringLine = "⏳ *ينتهي خلال {$warningDays} يوم*: *{$expiringCount}* تشغيلة (كمية: " . $this->formatQty((float) ($expiringStats->total_qty ?? 0)) . ')';
            if ($canViewCosts && (float) ($expiringStats->total_cost ?? 0) > 0) {
                $expiringLine .= ' · التكلفة: *' . number_format((float) $expiringStats->total_cost, 0) . " {$currency}*";
            }
            $output .= "{$expiringLine}\n";
        }

        $output .= "-----------------------------------\n";

        $showStore = !$user?->store_id && $batches->pluck('store_id')->unique()->count() > 1;

        foreach ($batches as $index => $batch) {
            /** @var ItemBatch $batch */
            $num = $index + 1;
            $itemName = $batch->item?->name ?? 'صنف غير محدد';
            $baseUnit = $batch->item?->baseUnit?->name ?? 'وحدة';
            $qtyText = $this->formatQty((float) $batch->current_quantity) . " {$baseUnit}";
            $expiryDate = $batch->expiry_date ? $batch->expiry_date->format('Y/m/d') : '-';
            $badge = $this->resolveBatchStatusBadge($batch, $warningDays, $today);
            $storeSuffix = $showStore ? ' · ' . ($batch->store?->name ?? 'الرئيسي') : '';

            $output .= "{$num}. *{$itemName}*\n";
            $output .= "   └ `{$batch->batch_number}` · *{$qtyText}* · {$expiryDate} ({$badge}){$storeSuffix}\n";
        }

        $remaining = $totalFiltered - $batches->count();
        if ($remaining > 0) {
            $output .= "\n💡 _توجد *{$remaining}* تشغيلات أخرى مطابقة. يمكنك التحديد بـ: `باتشات [اسم الصنف]` أو `الباتشات المنتهية`._";
        }

        return trim($output);
    }

    protected function resolveBatchStatusBadge(ItemBatch $batch, int $warningDays, string $today): string
    {
        if (!$batch->is_active) {
            return '⛔ موقوف';
        }

        $daysLeft = $batch->daysUntilExpiry($today);
        if ($daysLeft < 0) {
            $ago = abs($daysLeft);

            return "🔴 منتهي منذ {$ago} يوم";
        }

        if ($daysLeft === 0) {
            return '⏳ ينتهي اليوم';
        }

        if ($daysLeft <= $warningDays) {
            return "⏳ باقي {$daysLeft} يوم";
        }

        return '✅ صالح';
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
            return $this->formatQty($baseQty) . " {$baseUnitName}";
        }

        $remainingQty = abs($baseQty);
        $parts = [];

        foreach ($units as $itemUnit) {
            $factor = (float) $itemUnit->conversion_factor;
            $unitName = $itemUnit->unit?->name ?? 'وحدة';

            if ($remainingQty >= $factor) {
                $unitQty = (int) floor($remainingQty / $factor);
                $remainingQty = fmod($remainingQty, $factor);
                $parts[] = "{$unitQty} {$unitName}";
            }
        }

        if ($remainingQty > 0.0001 || empty($parts)) {
            $parts[] = $this->formatQty($remainingQty) . " {$baseUnitName}";
        }

        $result = implode(' و ', $parts);

        return $baseQty < 0 ? "-{$result}" : $result;
    }

    protected function normalizeArabic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }

    protected function formatQty(float $qty): string
    {
        return fmod($qty, 1.0) == 0.0
            ? number_format($qty, 0)
            : rtrim(rtrim(number_format($qty, 2, '.', ','), '0'), '.');
    }
}
