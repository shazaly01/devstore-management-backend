<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SalesRepresentative extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'code',
        'name',
        'phone',
        'email',
        'territory',
        'commission_rate',
        'account_id',
        'opening_balance',
        'current_balance',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'commission_rate' => 'decimal:2',
        'account_id'      => 'integer',
        'opening_balance' => 'decimal:2',
        'current_balance' => 'decimal:2',
        'is_active'       => 'boolean',
    ];

    /**
     * الحساب الحاكم الإجمالي لذمم ومستحقات مناديب المبيعات في الشجرة (2105)
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    /**
     * العملاء (الصيدليات) المسندون افتراضياً لهذا المندوب
     */
    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class, 'sales_representative_id');
    }

    /**
     * فواتير المبيعات والمرتجعات المرتبطة بهذا المندوب
     */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class, 'sales_representative_id');
    }

    /**
     * سندات القبض/التحصيل المرتبطة بهذا المندوب
     */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class, 'sales_representative_id');
    }

    /**
     * أسطر القيود اليومية المرتبطة بهذا المندوب كحساب مساعد (Sub-Ledger)
     */
    public function journalLines(): MorphMany
    {
        return $this->morphMany(JournalEntryLine::class, 'sub_ledger');
    }

    /**
     * فلترة المناديب النشطين فقط
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
