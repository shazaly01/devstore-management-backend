<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class StockAdjustment extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_CONFIRMED = 'confirmed';

    protected $fillable = [
        'adjustment_sequence',
        'adjustment_number',
        'store_id',
        'adjustment_date',
        'status',
        'notes',
        'user_id',
        'confirmed_by',
        'confirmed_at',
        'journal_entry_id',
    ];

    protected $casts = [
        'adjustment_sequence' => 'integer',
        'adjustment_date'     => 'datetime',
        'confirmed_at'        => 'datetime',
    ];

    public function isDraft(): bool
    {
        return ($this->status ?? self::STATUS_CONFIRMED) === self::STATUS_DRAFT;
    }

    public function isConfirmed(): bool
    {
        return ($this->status ?? self::STATUS_CONFIRMED) === self::STATUS_CONFIRMED;
    }

    /**
     * بوت مدمج لتوليد الأرقام والمتسلسلات المحمية تلقائياً عند الإنشاء
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($adjustment) {
            // التعديل: استخدام withTrashed() لتضمين حركات التسوية المحذوفة ناعماً وتفادي تكرار المتسلسلة
            $lastSequence = self::withTrashed()->max('adjustment_sequence');
            $nextSequence = $lastSequence ? $lastSequence + 1 : 1;

            $adjustment->adjustment_sequence = $nextSequence;
            $adjustment->adjustment_number = 'ADJ-' . str_pad($nextSequence, 4, '0', STR_PAD_LEFT);
            if (empty($adjustment->status)) {
                $adjustment->status = self::STATUS_CONFIRMED;
            }
        });
    }

    /**
     * تفاصيل الأصناف والسطور المتأثرة بهذه التسوية الجردية
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockAdjustmentItem::class, 'stock_adjustment_id');
    }

    /**
     * المستودع الخاضع لعملية التسوية
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    /**
     * المستخدم أو أمين المخزن الذي قام بالعملية
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * المستخدم الذي اعتمد ورحّل مستند التسوية الجردية
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * القيد المالي الناتج تلقائياً لتسوية الفروقات وعجز/فائض المخازن
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
