<?php

namespace App\Services;

use App\Models\Item;
use App\Models\ItemBatch;
use App\Models\ItemMovement;
use App\Models\ItemStock;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockMovementService
{
    /**
     * تسجيل حركة مخزنية جديدة وتحديث المخزون اللحظي (والتشغيلة إن وجدت) فوراً بالربط مع جدول الوحدات الجديد
     *
     * @param int $itemId معرف الصنف
     * @param int $storeId معرف المخزن
     * @param int $itemUnitId معرف السطر الرابط لوحدة الصنف من مصفوفة الوحدات
     * @param string $movementType (opening_stock, purchase, sales, transfer_in, transfer_out, adjustment)
     * @param string $documentNo رقم المستند المرجعي (رقم الفاتورة مثلاً)
     * @param string $unitName اسم الوحدة المستخدمة كـ Snapshot (قطعة، ربطة، صندوق)
     * @param float $quantity الكمية (موجبة للوارد، سالبة للصادر)
     * @param float $unitFactor معامل التحويل للوحدة الصغرى كـ Snapshot
     * @param float $costPrice سعر تكلفة الوحدة وقت الحركة
     * @param string|null $notes ملاحظات الحركة
     * @param int|null $userId معرف المستخدم المسؤول عن الحركة (اختياري)
     * @param int|null $itemBatchId معرف التشغيلة الاختياري (عند تفعيل نظام الباتش)
     * @return ItemMovement
     */
    public function recordMovement(
        int $itemId,
        int $storeId,
        int $itemUnitId, // تعديل معماري: استقبال معرف وحدة الصنف بدلاً من الوحدة المجردة
        string $movementType,
        string $documentNo,
        string $unitName,
        float $quantity,
        float $unitFactor,
        float $costPrice,
        ?string $notes = null,
        ?int $userId = null,
        ?int $itemBatchId = null
    ): ItemMovement {
        return DB::transaction(function () use (
            $itemId,
            $storeId,
            $itemUnitId,
            $movementType,
            $documentNo,
            $unitName,
            $quantity,
            $unitFactor,
            $costPrice,
            $notes,
            $userId,
            $itemBatchId
        ) {
            // 1. احتساب الكمية الصافية الفعلية بالوحدة الصغرى الأساسية لتوحيد الجرد
            $baseQuantity = round($quantity * $unitFactor, 4);

            $batchNumber = null;
            $expiryDate = null;

            // 2. قفل وتحديث رصيد التشغيلة (Batch) أولاً قبل جدول المخزون الموحد لمنع الـ Deadlock
            if ($itemBatchId !== null) {
                /** @var ItemBatch $batch */
                $batch = ItemBatch::withTrashed()
                    ->lockForUpdate()
                    ->findOrFail($itemBatchId);

                if ((int) $batch->item_id !== $itemId || (int) $batch->store_id !== $storeId) {
                    throw ValidationException::withMessages([
                        'items' => [
                            "عدم تطابق لوجستي: التشغيلة [{$batch->batch_number}] لا تنتمي إلى الصنف أو المستودع المحدد في الحركة."
                        ],
                    ]);
                }

                if ($batch->trashed()) {
                    $batch->restore();
                }

                $newBatchQty = round((float) $batch->current_quantity + $baseQuantity, 4);
                if (abs($newBatchQty) < 0.0001) {
                    $newBatchQty = 0.0000;
                }

                $batch->update([
                    'current_quantity' => $newBatchQty,
                ]);

                $batchNumber = $batch->batch_number;
                $expiryDate = $batch->expiry_date ? $batch->expiry_date->toDateString() : null;
            }

            // 3. تسجيل السجل التاريخي للحركة في دفتر اليومية المخزني بالربط مع المصفوفة الجديدة
            $movement = ItemMovement::create([
                'item_id'        => $itemId,
                'item_unit_id'   => $itemUnitId, // تعديل معماري حتمي للتوافق مع جدول item_barcodes و item_units
                'item_batch_id'  => $itemBatchId,
                'batch_number'   => $batchNumber,
                'expiry_date'    => $expiryDate,
                'store_id'       => $storeId,
                'movement_type'  => $movementType,
                'document_no'    => $documentNo,
                'unit_name_used' => $unitName,
                'quantity'       => $quantity,
                'unit_factor'    => $unitFactor,
                'base_quantity'  => $baseQuantity,
                'cost_price'     => $costPrice,
                'notes'          => $notes,
                'user_id'        => $userId ?? Auth::id() ?? 1, // حماية التشغيل الآمن للنظام في الـ Queues
            ]);

            // 4. تحديث جدول المخزون اللحظي الفوري الموحد بالوحدة الصغرى (Cache Table) مع القفل التزامني
            $stock = ItemStock::where('item_id', $itemId)
                ->where('store_id', $storeId)
                ->lockForUpdate()
                ->first();

            if (!$stock) {
                $stock = ItemStock::create([
                    'item_id'          => $itemId,
                    'store_id'         => $storeId,
                    'current_quantity' => 0.0000,
                ]);
            }

            $newStockQty = round((float) $stock->current_quantity + $baseQuantity, 4);
            if (abs($newStockQty) < 0.0001) {
                $newStockQty = 0.0000;
            }

            $stock->update([
                'current_quantity' => $newStockQty,
            ]);

            // 5. مزامنة أقرب تاريخ صلاحية في بطاقة الصنف عند التعامل مع التشغيلات
            if ($itemBatchId !== null) {
                $this->syncItemNearestExpiry($itemId);
            }

            return $movement;
        });
    }

    /**
     * إلغاء وعكس أثر حركات مخزنية مرتبطة بمستند معين (تمهيداً للتعديل أو الحذف المباشر)
     * ويعيد معرفات التشغيلات المتأثرة ليتم التحقق من أرصدتها بعد إعادة البناء.
     *
     * @return array<int, int>
     */
    public function clearDocumentMovements(string $documentNo): array
    {
        return DB::transaction(function () use ($documentNo) {
            // جلب كافة الحركات التاريخية المسجلة تحت هذا المستند بترتيب حتمي لمنع الـ Deadlock
            $movements = ItemMovement::where('document_no', $documentNo)
                ->orderBy('item_id')
                ->orderBy('store_id')
                ->orderBy('item_batch_id')
                ->orderBy('id')
                ->get();

            $affectedBatchIds = [];
            $affectedItemIds = [];

            foreach ($movements as $movement) {
                // 1. عكس الأثر الكمي على التشغيلة (Batch) أولاً لتوحيد ترتيب القفل مع recordMovement
                if ($movement->item_batch_id !== null) {
                    /** @var ItemBatch|null $batch */
                    $batch = ItemBatch::withTrashed()
                        ->lockForUpdate()
                        ->find($movement->item_batch_id);

                    if ($batch) {
                        if ($batch->trashed()) {
                            $batch->restore();
                        }

                        $revertedBatchQty = round((float) $batch->current_quantity - (float) $movement->base_quantity, 4);
                        if (abs($revertedBatchQty) < 0.0001) {
                            $revertedBatchQty = 0.0000;
                        }

                        $batch->update([
                            'current_quantity' => $revertedBatchQty,
                        ]);
                    }

                    $affectedBatchIds[] = (int) $movement->item_batch_id;
                    $affectedItemIds[] = (int) $movement->item_id;
                }

                // 2. عكس الأثر الكمي في جدول المخزون اللحظي الفوري الموحد بالوحدة الصغرى ثانياً
                $stock = ItemStock::where('item_id', $movement->item_id)
                    ->where('store_id', $movement->store_id)
                    ->lockForUpdate()
                    ->first();

                if ($stock) {
                    $revertedStockQty = round((float) $stock->current_quantity - (float) $movement->base_quantity, 4);
                    if (abs($revertedStockQty) < 0.0001) {
                        $revertedStockQty = 0.0000;
                    }

                    $stock->update([
                        'current_quantity' => $revertedStockQty,
                    ]);
                }

                // 3. حذف السجل التاريخي القديم
                $movement->delete();
            }

            foreach (array_unique($affectedItemIds) as $itemId) {
                $this->syncItemNearestExpiry($itemId);
            }

            return array_values(array_unique($affectedBatchIds));
        });
    }

    /**
     * تحديث حقل expiry_date في بطاقة الصنف بأقرب تاريخ صلاحية لتشغيلة نشطة ذات رصيد متاح
     */
    protected function syncItemNearestExpiry(int $itemId): void
    {
        $nearestActiveExpiry = ItemBatch::where('item_id', $itemId)
            ->where('is_active', true)
            ->where('current_quantity', '>', 0.0001)
            ->orderBy('expiry_date', 'asc')
            ->value('expiry_date');

        if ($nearestActiveExpiry === null) {
            $nearestActiveExpiry = ItemBatch::where('item_id', $itemId)
                ->orderBy('expiry_date', 'desc')
                ->value('expiry_date');
        }

        $formatted = $nearestActiveExpiry
            ? Carbon::parse($nearestActiveExpiry)->toDateString()
            : null;

        Item::where('id', $itemId)->update([
            'expiry_date' => $formatted,
        ]);
    }
}