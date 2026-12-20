<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Item;
use App\Models\Setting;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppCostCenterResolverService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class LowStockQueryHandler implements QueryHandlerInterface
{
    protected WhatsAppMessageFormatter $fmt;
    protected WhatsAppCostCenterResolverService $costCenters;

    public function __construct(
        ?WhatsAppMessageFormatter $fmt = null,
        ?WhatsAppCostCenterResolverService $costCenters = null
    ) {
        $this->fmt         = $fmt ?? app(WhatsAppMessageFormatter::class);
        $this->costCenters = $costCenters ?? app(WhatsAppCostCenterResolverService::class);
    }

    public function getIntentName(): string
    {
        return 'low_stock';
    }

    public function getDescription(): string
    {
        return 'استعلام عن النواقص وأعلى 10 أصناف وصلت للحد الأدنى للمخزون أو قاربت على النفاد.';
    }

    public function handle(array $parsedIntent): string
    {
        $rawCenter = $parsedIntent['cost_center'] ?? $parsedIntent['branch'] ?? null;
        $resolved  = $this->costCenters->resolve(is_string($rawCenter) ? $rawCenter : null);

        if ($resolved['not_found'] && $resolved['query'] !== null) {
            return $this->costCenters->notFoundMessage($resolved['query']);
        }

        $storeIds   = [];
        $scopeLabel = $resolved['cost_center']?->name;

        if (!empty($resolved['ids'])) {
            $storeIds = $this->costCenters->resolveStoreIds($resolved['ids']);
            if (empty($storeIds)) {
                return "ℹ️ لا توجد مخازن مرتبطة بمركز التكلفة ({$scopeLabel}) حالياً.";
            }
        }

        try {
            $items = $this->fetchLowStockQuery($storeIds);

            if ($items->isEmpty()) {
                $scopeText = $scopeLabel !== null ? " في {$scopeLabel}" : '';

                return "✅ لا توجد نواقص حرجة{$scopeText} حالياً.";
            }

            $blocks = [];
            foreach ($items as $index => $item) {
                $qty          = (float) $item->total_qty;
                $physicalQty  = isset($item->physical_qty) ? (float) $item->physical_qty : $qty;
                $reorderLevel = (float) $item->total_reorder_level;
                $unit         = $item->baseUnit->name ?? 'وحدة';
                $unusableQty  = round(max(0.0, $physicalQty - $qty), 2);

                $details = [];
                if ($unusableQty > 0.0001) {
                    $details[] = 'الصالح للبيع: ' . $this->fmt->bold($this->fmt->qty($qty) . " {$unit}");
                    $details[] = 'منتهي/موقوف: ' . $this->fmt->qty($unusableQty) . " {$unit}";
                } else {
                    $details[] = 'المتبقي: ' . $this->fmt->bold($this->fmt->qty($qty) . " {$unit}");
                }

                if ($reorderLevel > 0) {
                    $details[] = 'حد الطلب: ' . $this->fmt->qty($reorderLevel) . " {$unit}";
                }

                $blocks[] = $this->fmt->numbered($index + 1, (string) $item->name, $details);
            }

            return $this->fmt->joinSections([
                $this->fmt->header('⚠️', 'تقرير النواقص', $scopeLabel),
                implode("\n", $blocks),
                $this->fmt->italic('يوصى بطلب الشراء لتفادي نفاد المخزون.'),
            ]);
        } catch (Throwable $e) {
            Log::error('LowStockQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج تقرير النواقص حالياً، يرجى المحاولة لاحقاً.';
        }
    }

    /**
     * @param  array<int, int>  $storeIds
     */
    protected function fetchLowStockQuery(array $storeIds = [])
    {
        $useSellableBatches = (bool) Setting::get('inventory_enable_batches', false)
            && (bool) Setting::get('inventory_block_expired_sale', true);

        if ($useSellableBatches) {
            $today = Carbon::today()->toDateString();

            $stocksSub = DB::table('item_stocks')
                ->when(!empty($storeIds), fn ($q) => $q->whereIn('store_id', $storeIds))
                ->select('item_id')
                ->selectRaw('COALESCE(SUM(current_quantity), 0) as stock_qty')
                ->selectRaw('COALESCE(SUM(reorder_level), 0) as total_reorder_level')
                ->groupBy('item_id');

            $batchesSub = DB::table('item_batches')
                ->whereNull('deleted_at')
                ->where('is_active', true)
                ->whereDate('expiry_date', '>=', $today)
                ->when(!empty($storeIds), fn ($q) => $q->whereIn('store_id', $storeIds))
                ->select('item_id')
                ->selectRaw('COALESCE(SUM(current_quantity), 0) as sellable_batch_qty')
                ->groupBy('item_id');

            return Item::query()
                ->leftJoinSub($stocksSub, 'stocks_agg', 'items.id', '=', 'stocks_agg.item_id')
                ->leftJoinSub($batchesSub, 'batches_agg', 'items.id', '=', 'batches_agg.item_id')
                ->where('items.item_type', 'product')
                ->where('items.is_active', true)
                ->whereNull('items.deleted_at')
                ->select(
                    'items.id',
                    'items.name',
                    'items.base_unit_id',
                    DB::raw('CASE WHEN items.track_batches = 1 AND items.is_composite = 0 THEN COALESCE(batches_agg.sellable_batch_qty, 0) ELSE COALESCE(stocks_agg.stock_qty, 0) END as total_qty'),
                    DB::raw('COALESCE(stocks_agg.stock_qty, 0) as physical_qty'),
                    DB::raw('COALESCE(stocks_agg.total_reorder_level, 0) as total_reorder_level')
                )
                ->whereRaw(
                    '(CASE WHEN items.track_batches = 1 AND items.is_composite = 0 THEN COALESCE(batches_agg.sellable_batch_qty, 0) ELSE COALESCE(stocks_agg.stock_qty, 0) END) <= CASE WHEN COALESCE(stocks_agg.total_reorder_level, 0) > 0 THEN COALESCE(stocks_agg.total_reorder_level, 0) ELSE 5 END'
                )
                ->orderBy('total_qty', 'asc')
                ->take(10)
                ->with('baseUnit')
                ->get();
        }

        return Item::query()
            ->leftJoin('item_stocks', function ($join) use ($storeIds): void {
                $join->on('items.id', '=', 'item_stocks.item_id');
                if (!empty($storeIds)) {
                    $join->whereIn('item_stocks.store_id', $storeIds);
                }
            })
            ->where('items.item_type', 'product')
            ->where('items.is_active', true)
            ->whereNull('items.deleted_at')
            ->groupBy('items.id', 'items.name', 'items.base_unit_id')
            ->select(
                'items.id',
                'items.name',
                'items.base_unit_id',
                DB::raw('COALESCE(SUM(item_stocks.current_quantity), 0) as total_qty'),
                DB::raw('COALESCE(SUM(item_stocks.reorder_level), 0) as total_reorder_level')
            )
            ->havingRaw('total_qty <= CASE WHEN total_reorder_level > 0 THEN total_reorder_level ELSE 5 END')
            ->orderBy('total_qty', 'asc')
            ->take(10)
            ->with('baseUnit')
            ->get();
    }
}
