<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class StockTransferItemBatch extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'stock_transfer_id',
        'stock_transfer_item_id',
        'from_item_batch_id',
        'to_item_batch_id',
        'batch_number',
        'expiry_date',
        'quantity',
        'unit_factor',
        'base_quantity',
        'unit_cost',
    ];

    protected $casts = [
        'stock_transfer_id'      => 'integer',
        'stock_transfer_item_id' => 'integer',
        'from_item_batch_id'     => 'integer',
        'to_item_batch_id'       => 'integer',
        'expiry_date'            => 'date',
        'quantity'               => 'decimal:4',
        'unit_factor'            => 'decimal:4',
        'base_quantity'          => 'decimal:4',
        'unit_cost'              => 'decimal:4',
    ];

    public function stockTransfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    public function stockTransferItem(): BelongsTo
    {
        return $this->belongsTo(StockTransferItem::class, 'stock_transfer_item_id');
    }

    public function fromBatch(): BelongsTo
    {
        return $this->belongsTo(ItemBatch::class, 'from_item_batch_id');
    }

    public function toBatch(): BelongsTo
    {
        return $this->belongsTo(ItemBatch::class, 'to_item_batch_id');
    }
}
