<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class SaleItemBatch extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'sale_item_batches';

    protected $fillable = [
        'sale_id',
        'sale_item_id',
        'item_batch_id',
        'batch_number',
        'expiry_date',
        'quantity',
        'unit_factor',
        'base_quantity',
    ];

    protected $casts = [
        'sale_id'       => 'integer',
        'sale_item_id'  => 'integer',
        'item_batch_id' => 'integer',
        'expiry_date'   => 'date',
        'quantity'      => 'float',
        'unit_factor'   => 'float',
        'base_quantity' => 'float',
    ];

    /**
     * رأس فاتورة المبيعات أو المرتجع
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    /**
     * سطر الصنف في فاتورة المبيعات أو المرتجع
     */
    public function saleItem(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class, 'sale_item_id');
    }

    /**
     * الباتش الذي تم الصرف منه أو الإرجاع إليه
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ItemBatch::class, 'item_batch_id');
    }
}