<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class SaleInstallmentPayment extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'sale_installment_id',
        'voucher_id',
        'sale_id',
        'customer_id',
        'amount',
        'payment_date',
        'notes',
    ];

    protected $casts = [
        'sale_installment_id' => 'integer',
        'voucher_id'          => 'integer',
        'sale_id'             => 'integer',
        'customer_id'         => 'integer',
        'amount'              => 'float',
        'payment_date'        => 'date',
    ];

    /**
     * القسط الذي تم تسويته بهذه الدفعة
     */
    public function installment(): BelongsTo
    {
        return $this->belongsTo(SaleInstallment::class, 'sale_installment_id');
    }

    /**
     * سند القبض المالي المولَّد لهذه الدفعة
     */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class, 'voucher_id');
    }

    /**
     * فاتورة المبيعات الأصلية المرتبطة بالقسط
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    /**
     * العميل صاحب السداد
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
}