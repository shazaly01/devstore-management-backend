<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class JournalEntry extends Model
{
    use HasFactory, SoftDeletes;

    public const TYPE_JOURNAL         = 'journal';
    public const TYPE_RECEIPT         = 'receipt';
    public const TYPE_PAYMENT         = 'payment';
    public const TYPE_OPENING_BALANCE = 'opening_balance';
    public const TYPE_ADJUSTMENT      = 'adjustment';
    public const TYPE_CLOSING         = 'closing';

    protected $fillable = [
        'entry_number',
        'entry_date',
        'type',
        'notes',
        'user_id',
        'fiscal_year_id',
    ];

    protected $casts = [
        'entry_date' => 'date',
    ];

    /**
     * علاقة تفاصيل القيد أو السند (الأسطر المكونة للحركة المادية)
     */
    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class, 'journal_entry_id');
    }

    /**
     * المستخدم الذي قام بإنشاء وتسجيل هذه الحركة المالية
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withDefault();
    }

    /**
     * السنة المالية التي ينتمي إليها القيد المالي (اختياري لدعم القيود التاريخية)
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class, 'fiscal_year_id');
    }

    /**
     * علاقة عكسية برمجية صلبة لجلب فاتورة المبيعات المرتبطة بهذا القيد إن وجدت
     */
    public function sale(): HasOne
    {
        return $this->hasOne(Sale::class, 'journal_entry_id');
    }

    /**
     * علاقة عكسية برمجية صلبة لجلب فاتورة المشتريات المرتبطة بهذا القيد إن وجدت
     */
    public function purchase(): HasOne
    {
        return $this->hasOne(Purchase::class, 'journal_entry_id');
    }

    /**
     * علاقة عكسية برمجية صلبة لجلب السند المالي الموحد (قبض أو صرف) المرتبط بهذا القيد إن وجدت
     */
    public function voucher(): HasOne
    {
        return $this->hasOne(Voucher::class, 'journal_entry_id');
    }

    /**
     * علاقة عكسية لجلب سند التحويل المخزني المرتبط بهذا القيد إن وجد
     */
    public function stockTransfer(): HasOne
    {
        return $this->hasOne(StockTransfer::class, 'journal_entry_id');
    }

    /**
     * علاقة عكسية لجلب ترحيل الرواتب المرتبط بهذا القيد إن وجد
     */
    public function payrollRun(): HasOne
    {
        return $this->hasOne(PayrollRun::class, 'journal_entry_id');
    }
}
