<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class FiscalYear extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_OPEN   = 'open';
    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'name',
        'start_date',
        'end_date',
        'status',
        'notes',
        'closed_at',
        'closed_by',
        'closing_journal_entry_id',
    ];

    protected $casts = [
        'start_date'               => 'date',
        'end_date'                 => 'date',
        'closed_at'                => 'datetime',
        'closing_journal_entry_id' => 'integer',
    ];

    /**
     * القيود المحاسبية المرتبطة بهذه السنة المالية
     */
    public function journalEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class, 'fiscal_year_id');
    }

    /**
     * قيد الإقفال السنوي المولد تلقائياً عند إغلاق السنة المالية
     */
    public function closingJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'closing_journal_entry_id');
    }

    /**
     * المستخدم الذي قام بإغلاق السنة المالية
     */
    public function closedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by')->withDefault();
    }

    /**
     * التحقق مما إذا كانت السنة المالية مفتوحة
     */
    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    /**
     * التحقق مما إذا كانت السنة المالية مغلقة
     */
    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    /**
     * نطاق الاستعلام للسنوات المالية المفتوحة فقط
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_OPEN);
    }

    /**
     * نطاق الاستعلام للعثور على السنة المالية التي تغطي تاريخاً محدداً
     */
    public function scopeContainingDate(Builder $query, string|Carbon $date): Builder
    {
        $dateString = Carbon::parse($date)->toDateString();

        return $query
            ->whereDate('start_date', '<=', $dateString)
            ->whereDate('end_date', '>=', $dateString);
    }
}
