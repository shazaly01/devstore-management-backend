<?php

namespace App\Services\WhatsApp\Handlers;

use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\Traits\HandlesBranchConnections;
use App\Models\Item;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class LowStockQueryHandler implements QueryHandlerInterface
{
    use HandlesBranchConnections;

    public function getIntentName(): string
    {
        return 'low_stock';
    }

    public function getDescription(): string
    {
        return 'استعلام عن النواقص وأعلى 10 أصناف وخامات منخفضة وصلت للحد الأدنى للمخزون أو قاربت على النفاد.';
    }

    public function handle(array $parsedIntent): string
    {
        $targetBranch = $parsedIntent['branch'] ?? 'all';
        $availableBranchConnections = $this->getAvailableBranchConnections();

        if (empty($availableBranchConnections)) {
            return $this->handleSingleConnection();
        }

        return $this->handleMultiBranchConnections($targetBranch, $availableBranchConnections);
    }

    /**
     * معالجة الاستعلام في نمط قاعدة البيانات الواحدة
     */
    protected function handleSingleConnection(): string
    {
        try {
            $items = $this->fetchLowStockQuery(null);

            if ($items->isEmpty()) {
                return "✅ *ممتاز!* لا توجد أي أصناف أو خامات وصلت للحد الأدنى للمخزون حالياً.";
            }

            $lowStockItems = [];
            foreach ($items as $item) {
                $lowStockItems[] = [
                    'name'          => $item->name,
                    'qty'           => (float) $item->total_qty,
                    'physical_qty'  => isset($item->physical_qty) ? (float) $item->physical_qty : (float) $item->total_qty,
                    'reorder_level' => (float) $item->total_reorder_level,
                    'unit'          => $item->baseUnit->name ?? 'وحدة',
                    'branch'        => 'المركز الرئيسي',
                ];
            }

            return $this->formatWhatsAppOutput($lowStockItems, 'all');

        } catch (Throwable $e) {
            Log::error("LowStockQueryHandler SingleConnection Error: " . $e->getMessage());

            return "⚠️ تعذر استخراج تقرير النواقص حالياً، يرجى المحاولة لاحقاً.";
        }
    }

    /**
     * معالجة الاستعلام لنمط الفروع المتعددة
     */
    protected function handleMultiBranchConnections(string $targetBranch, array $availableBranchConnections): string
    {
        $connectionsToQuery = $this->resolveConnectionsToQuery($targetBranch, $availableBranchConnections);
        $lowStockItems = [];

        foreach ($connectionsToQuery as $branchKey => $connectionName) {
            try {
                $items = $this->fetchLowStockQuery($connectionName);

                foreach ($items as $item) {
                    $lowStockItems[] = [
                        'name'          => $item->name,
                        'qty'           => (float) $item->total_qty,
                        'reorder_level' => (float) $item->total_reorder_level,
                        'unit'          => $item->baseUnit->name ?? 'وحدة',
                        'branch'        => $this->getBranchLabel($branchKey),
                    ];
                }
            } catch (Throwable $e) {
                Log::error("LowStockQueryHandler Error [{$branchKey}]: " . $e->getMessage());
            }
        }

        if (empty($lowStockItems)) {
            return "✅ *ممتاز!* لا توجد أي أصناف أو خامات وصلت للحد الأدنى للمخزون حالياً.";
        }

        usort($lowStockItems, fn($a, $b) => $a['qty'] <=> $b['qty']);
        $top10LowStock = array_slice($lowStockItems, 0, 10);

        return $this->formatWhatsAppOutput($top10LowStock, $targetBranch);
    }

    /**
     * استعلام مباشر عالي الكفاءة لقاعدة البيانات بدلاً من الفلترة البرمجية بالذاكرة
     */
    protected function fetchLowStockQuery(?string $connection)
    {
        $useSellableBatches = empty($connection)
            && (bool) Setting::get('inventory_enable_batches', false)
            && (bool) Setting::get('inventory_block_expired_sale', true);

        if ($useSellableBatches) {
            $today = Carbon::today()->toDateString();

            $stocksSub = DB::table('item_stocks')
                ->select('item_id')
                ->selectRaw('COALESCE(SUM(current_quantity), 0) as stock_qty')
                ->selectRaw('COALESCE(SUM(reorder_level), 0) as total_reorder_level')
                ->groupBy('item_id');

            $batchesSub = DB::table('item_batches')
                ->whereNull('deleted_at')
                ->where('is_active', true)
                ->whereDate('expiry_date', '>=', $today)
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

        $query = !empty($connection) ? Item::on($connection) : Item::query();

        return $query->leftJoin('item_stocks', 'items.id', '=', 'item_stocks.item_id')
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

    /**
     * تنسيق تقرير النواقص النهائي
     */
    protected function formatWhatsAppOutput(array $items, string $targetBranch): string
    {
        $branchTitle = ($targetBranch !== 'all' && isset($this->branchLabels[$targetBranch]))
            ? "({$this->branchLabels[$targetBranch]})"
            : "(جميع الفروع)";

        $output = "⚠️ *تنبيه النواقص والأصناف الحرجة {$branchTitle}*\n";
        $output .= "-----------------------------------\n";

        foreach ($items as $index => $item) {
            $rank = $index + 1;
            $name = $item['name'];
            $qty = number_format($item['qty'], 2);
            $reorderLevel = $item['reorder_level'] > 0 ? number_format($item['reorder_level'], 2) : 'غير محدد';
            $unit = $item['unit'];
            $branch = $item['branch'];

            $physicalQty = isset($item['physical_qty']) ? (float) $item['physical_qty'] : (float) $item['qty'];
            $unusableQty = round(max(0.0, $physicalQty - (float) $item['qty']), 2);

            $output .= "{$rank}️⃣ *{$name}*\n";
            if ($unusableQty > 0.0001) {
                $output .= "   ├ الصالح للبيع: *{$qty} {$unit}* _(يوجد " . number_format($unusableQty, 2) . " منتهي/موقوف)_\n";
            } else {
                $output .= "   ├ المتبقي: *{$qty} {$unit}*\n";
            }
            if ($item['reorder_level'] > 0) {
                $output .= "   ├ حد الأمان: {$reorderLevel} {$unit}\n";
            }
            $output .= "   └ الفرع: {$branch}\n\n";
        }

        $output .= "-----------------------------------\n";
        $output .= "💡 *توصية*: يرجى إصدار أذونات الشراء لتفادي توقف العمل.";

        return trim($output);
    }
}