<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class SaleItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'sale_id',
        'item_id',
        'item_unit_id',
        'item_batch_id',
        'batch_number',
        'expiry_date',
        'length',
        'width',
        'is_designed',
        'quantity',
        'items_per_sheet', // [إضافة الميزة الجديدة]: عدد القطع في الفرخ أو الورقة
        'unit_price',
        'price_type',
        'subtotal',
        'discount_amount',
        'grand_total',
    ];

    protected $casts = [
        'sale_id'         => 'integer',
        'item_id'         => 'integer',
        'item_unit_id'    => 'integer',
        'item_batch_id'   => 'integer',
        'expiry_date'     => 'date',
        'length'          => 'float',
        'width'           => 'float',
        'is_designed'     => 'boolean',
        'quantity'        => 'float',
        'items_per_sheet' => 'integer', // كاست عددي صحيح صارم لعدد القطع
        'unit_price'      => 'float',
        'price_type'      => 'string',
        'subtotal'        => 'float',
        'discount_amount' => 'float',
        'grand_total'     => 'float',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'item_id');
    }

    public function itemUnit(): BelongsTo
    {
        return $this->belongsTo(ItemUnit::class, 'item_unit_id');
    }

    /**
     * الكود المطبوع بدل اسم الصنف: باركود الوحدة المباعة، ثم أي باركود للصنف، ثم رقم الصنف.
     * لا يُرجع اسم الصنف أبداً حتى لا ينكشف في الفاتورة
     */
    public function printCode(): string
    {
        $barcodes = $this->item?->barcodes ?? collect();
        $barcode = $barcodes->firstWhere('item_unit_id', $this->item_unit_id) ?? $barcodes->first();

        return $barcode?->barcode ?: "صنف {$this->item_id}";
    }

    /**
     * ارتباط السطر بالتشغيلة المحددة يدوياً أو الأساسية (Batch)
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ItemBatch::class, 'item_batch_id');
    }

    /**
     * تخصيصات التشغيلات المصروفة أو المرتجعة لهذا السطر (يدعم تعدد الباتشات للسطر الواحد)
     */
    public function batchAllocations(): HasMany
    {
        return $this->hasMany(SaleItemBatch::class, 'sale_item_id');
    }
}