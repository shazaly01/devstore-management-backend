<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayrollRun extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'period',
        'run_date',
        'total_amount',
        'journal_entry_id',
        'user_id',
        'notes',
    ];

    protected $casts = [
        'run_date'     => 'date',
        'total_amount' => 'decimal:2',
    ];

    /**
     * أسطر الترحيل (سطر لكل موظف)
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PayrollRunLine::class, 'payroll_run_id');
    }

    /**
     * القيد المحاسبي الناتج عن ترحيل الرواتب
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    /**
     * المستخدم الذي نفّذ الترحيل
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * عرض الشهر بصيغة MM/YYYY للبيانات والبيانات المطبوعة
     */
    public function getPeriodLabelAttribute(): string
    {
        [$year, $month] = array_pad(explode('-', (string) $this->period), 2, '');

        return "{$month}/{$year}";
    }
}
