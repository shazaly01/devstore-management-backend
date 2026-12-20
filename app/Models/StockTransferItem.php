<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockTransferItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'stock_transfer_id',
        'item_id',
        'item_unit_id',
        'item_batch_id',
        'batch_number',
        'expiry_date',
        'quantity',
        'unit_factor',
        'base_quantity',
        'unit_cost',
        'total_cost',
    ];

    protected $casts = [
        'stock_transfer_id' => 'integer',
        'item_id'           => 'integer',
        'item_unit_id'      => 'integer',
        'item_batch_id'     => 'integer',
        'expiry_date'       => 'date',
        'quantity'          => 'decimal:4',
        'unit_factor'       => 'decimal:4',
        'base_quantity'     => 'decimal:4',
        'unit_cost'         => 'decimal:4',
        'total_cost'        => 'decimal:2',
    ];

    /**
     * رأس سند التحويل المخزني
     */
    public function stockTransfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    /**
     * الصنف المحوّل
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'item_id');
    }

    /**
     * وحدة الصنف المستخدمة في التحويل
     */
    public function itemUnit(): BelongsTo
    {
        return $this->belongsTo(ItemUnit::class, 'item_unit_id');
    }

    /**
     * التشغيلة المختارة يدوياً (اختياري عند تفعيل الباتشات)
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ItemBatch::class, 'item_batch_id');
    }

    /**
     * توزيعات التشغيلات الفعلية المنقولة لهذا السطر (FEFO أو يدوي)
     */
    public function batchAllocations(): HasMany
    {
        return $this->hasMany(StockTransferItemBatch::class, 'stock_transfer_item_id');
    }
}
