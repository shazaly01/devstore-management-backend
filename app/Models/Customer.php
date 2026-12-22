<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Customer extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'phone',
        'email',
        'credit_limit',
        'account_id',
        'opening_balance', // حقل الرصيد الافتتاحي للتأسيس
        'current_balance', // حقل الرصيد الحالي الفيزيائي لحل مشكلة الأداء N+1
        'price_list_id',   // [الإضافة الحالية]: لربط العميل بفئة الأسعار المستهدفة A أو B
        'sales_representative_id', // المندوب الافتراضي المسند للعميل (اختياري)
    ];

    protected $casts = [
        'credit_limit'            => 'decimal:2',
        'opening_balance'         => 'decimal:2',
        'current_balance'         => 'decimal:2',
        'price_list_id'           => 'integer', // [الإضافة الحالية]: لضمان عودة المعرف كرقماً صحيحاً
        'sales_representative_id' => 'integer',
    ];

    /**
     * الحساب الرئيسي الإجمالي للعملاء المرتبط بهذا العميل في الشجرة
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    /**
     * [الإضافة الحالية]: فئة قائمة الأسعار المرتبطة بالعميل الحالي لتحديد نمط التسعير
     */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class, 'price_list_id');
    }

    /**
     * المندوب الافتراضي المسند لهذا العميل (عند تفعيل نظام المناديب)
     */
    public function salesRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class, 'sales_representative_id');
    }

    /**
     * الموظف المرتبط بهذا العميل (عند استخدامه لتسجيل مشتريات الموظف الشخصية)
     */
    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class, 'customer_id');
    }

    /**
     * فواتير المبيعات والمرتجعات الخاصة بهذا العميل
     */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class, 'customer_id');
    }

    /**
     * جدول الأقساط والدفعات المجدولة المستحقة على هذا العميل
     */
    public function installments(): HasMany
    {
        return $this->hasMany(SaleInstallment::class, 'customer_id')
            ->orderBy('due_date')
            ->orderBy('installment_number');
    }

    /**
     * سجل دفعات وسندات تحصيل الأقساط الخاصة بهذا العميل
     */
    public function installmentPayments(): HasMany
    {
        return $this->hasMany(SaleInstallmentPayment::class, 'customer_id');
    }

    /**
     * أسطر القيود اليومية المرتبطة بهذا العميل كحساب مساعد
     */
    public function journalLines()
    {
        return $this->morphMany(JournalEntryLine::class, 'sub_ledger');
    }
}