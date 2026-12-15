<?php

namespace App\Models;

use App\Services\SequenceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Voucher extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'voucher_type',
        'voucher_sequence',
        'voucher_number',
        'account_id',
        'cost_center_id',
        'sales_representative_id',
        'commission_rate',
        'commission_amount',
        'sub_ledger_type',
        'sub_ledger_id',
        'payment_method',
        'fund_account_id',
        'treasury_id',
        'bank_id',
        'amount',
        'voucher_date',
        'notes',
        'user_id',
        'journal_entry_id',
    ];

    protected $casts = [
        'voucher_sequence'        => 'integer',
        'cost_center_id'          => 'integer',
        'sales_representative_id' => 'integer',
        'commission_rate'         => 'float',
        'commission_amount'       => 'float',
        'amount'                  => 'float',
        'voucher_date'            => 'datetime',
    ];

    /**
     * بوت مدمج لتوليد المتسلسلات والرموز المحمية آلياً عند الإنشاء الفعلي
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($voucher) {
            $documentCode = $voucher->voucher_type === 'receipt'
                ? Sequence::MODEL_VOUCHER_RECEIPT
                : Sequence::MODEL_VOUCHER_PAYMENT;

            $generated = app(SequenceService::class)->generate(
                $documentCode,
                $voucher->cost_center_id ? (int) $voucher->cost_center_id : null,
                $voucher->voucher_date
            );

            $voucher->voucher_sequence = $generated['sequence'];
            $voucher->voucher_number   = $generated['number'];
        });
    }

    /**
     * ارتباط السند بالحساب المالي المستهدف (شجرة الحسابات العامة)
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    /**
     * ارتباط السند بمركز التكلفة (اختياري)
     */
    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'cost_center_id');
    }

    /**
     * ارتباط سند القبض بمندوب المبيعات المحصّل (اختياري)
     */
    public function salesRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class, 'sales_representative_id');
    }

    /**
     * ارتباط السند بحساب النقدية الإجمالي (حساب الخزائن أو البنوك التجميعي الثابت)
     */
    public function fundAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'fund_account_id');
    }

    /**
     * ارتباط السند بالخزنة الفرعية المحتضنة للحركة النقدية (Sub-ledger)
     */
    public function treasury(): BelongsTo
    {
        return $this->belongsTo(Treasury::class, 'treasury_id');
    }

    /**
     * ارتباط السند بالبنك الفرعي المحتضن للحركة الإلكترونية (Sub-ledger)
     */
    public function bank(): BelongsTo
    {
        return $this->belongsTo(Bank::class, 'bank_id');
    }

    /**
     * ارتباط مرن لربط السند بكيان الحساب المساعد التابع للأستاذ العام (عميل، مورد، مصروف)
     */
    public function subLedger(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * الأقساط التي تم سدادها أو تسويتها بموجب سند القبض هذا
     */
    public function installmentPayments(): HasMany
    {
        return $this->hasMany(SaleInstallmentPayment::class, 'voucher_id');
    }

    /**
     * ارتباط السند بالموظف منشئ المعاملة
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * ارتباط السند بالقيد المالي التلقائي الناتج عنه في دفتر اليومية
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}