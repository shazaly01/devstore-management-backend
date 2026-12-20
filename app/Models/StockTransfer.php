<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class StockTransfer extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_DRAFT     = 'draft';
    public const STATUS_CONFIRMED = 'confirmed';

    protected $fillable = [
        'transfer_number',
        'transfer_date',
        'from_store_id',
        'to_store_id',
        'from_cost_center_id',
        'to_cost_center_id',
        'status',
        'total_cost',
        'notes',
        'journal_entry_id',
        'user_id',
        'confirmed_by',
        'confirmed_at',
    ];

    protected $casts = [
        'transfer_date'       => 'date',
        'from_store_id'       => 'integer',
        'to_store_id'         => 'integer',
        'from_cost_center_id' => 'integer',
        'to_cost_center_id'   => 'integer',
        'total_cost'          => 'decimal:2',
        'journal_entry_id'    => 'integer',
        'user_id'             => 'integer',
        'confirmed_by'        => 'integer',
        'confirmed_at'        => 'datetime',
    ];

    /**
     * التحقق مما إذا كان السند في وضع المسودة (بدون أثر مخزني أو مالي)
     */
    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    /**
     * التحقق مما إذا كان السند مؤكداً ومرحّلاً
     */
    public function isConfirmed(): bool
    {
        return $this->status === self::STATUS_CONFIRMED || $this->status === null;
    }

    /**
     * المخزن المُرسل (المصدر)
     */
    public function fromStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'from_store_id');
    }

    /**
     * المخزن المستلم (الوجهة)
     */
    public function toStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'to_store_id');
    }

    /**
     * لقطة مركز تكلفة المخزن المصدر وقت التحويل (اختيارية)
     */
    public function fromCostCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'from_cost_center_id');
    }

    /**
     * لقطة مركز تكلفة المخزن الوجهة وقت التحويل (اختيارية)
     */
    public function toCostCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'to_cost_center_id');
    }

    /**
     * أسطر الأصناف المحولة
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class, 'stock_transfer_id');
    }

    /**
     * توزيعات التشغيلات الفعلية المرتبطة بالتحويل
     */
    public function batchAllocations(): HasMany
    {
        return $this->hasMany(StockTransferItemBatch::class, 'stock_transfer_id');
    }

    /**
     * القيد المحاسبي الناتج عن اعتماد التحويل
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    /**
     * المستخدم منشئ سند التحويل
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * المستخدم الذي قام باعتماد وترحيل السند
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
