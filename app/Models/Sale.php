<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Services\SequenceService;
use Illuminate\Support\Str;

class Sale extends Model
{
    use HasFactory, SoftDeletes;

    // ثوابت الحالات التشغيلية لورشة التنفيذ لتوحيد الكود في النظام
    const STATUS_PENDING = 'pending';
    const STATUS_PROCESSING = 'processing';
    const STATUS_ON_HOLD = 'on_hold';
    const STATUS_COMPLETED = 'completed';

    // حالات دورة حياة فاتورة المبيعات (مسودة / مؤكدة ومرحّلة) ومصدر الإنشاء
    public const STATUS_DRAFT = 'draft';
    public const STATUS_CONFIRMED = 'confirmed';
    public const SOURCE_WEB = 'web';
    public const SOURCE_WHATSAPP = 'whatsapp';
    public const SOURCE_REP_APP = 'rep_app';

    protected $fillable = [
        'uuid',
        'invoice_type',
        'status',
        'source',
        'invoice_sequence',
        'invoice_number',
        'parent_id',
        'store_id',
        'cost_center_id',
        'treasury_id',
        'bank_id',
        'cash_amount',
        'bank_amount',
        'customer_id',
        'sales_representative_id',
        'sales_commission_rate',
        'sales_commission_amount',
        'collection_representative_id',
        'commission_rate',
        'commission_amount',
        'user_id',
        'confirmed_by',
        'confirmed_at',
        'designer_id', // [إضافة]: معرف المصمم المسؤول ماليّاً
        'journal_entry_id',
        'invoice_date',
        'payment_type',
        'subtotal',
        'discount_amount',
        'tax_amount',
        'grand_total',
        'designer_meter_price', // [إضافة]: سعر المتر المتغير للفاتورة الحالية
        'design_commission',    // [إضافة]: إجمالي عمولة المصمم المحسوبة للفاتورة
        'notes',
        'production_status',    // [إضافة]: الحالة التشغيلية الخاصة بفني الطباعة والورشة
        'sale_type',            // [إضافة جديدة]: نوع المبيعات لوجستياً (indoor / outdoor)
        'customer_name_text',   // [إضافة جديدة]: اسم العميل النصي الحر للطلبات الخارجية
        'print_item_codes',     // طباعة باركود الصنف بدل اسمه في الفاتورة الحرارية
    ];

    protected $casts = [
        'uuid'                 => 'string',
        'status'               => 'string',
        'source'               => 'string',
        'invoice_sequence'     => 'integer',
        'cost_center_id'       => 'integer',
        'confirmed_by'         => 'integer',
        'confirmed_at'         => 'datetime',
        'invoice_date'         => 'datetime',
        'subtotal'             => 'float',
        'discount_amount'      => 'float',
        'tax_amount'           => 'float',
        'grand_total'          => 'float',
        'cash_amount'             => 'decimal:2',
        'bank_amount'             => 'decimal:2',
        'sales_representative_id'      => 'integer',
        'sales_commission_rate'        => 'float',
        'sales_commission_amount'      => 'float',
        'collection_representative_id' => 'integer',
        'commission_rate'              => 'float',
        'commission_amount'            => 'float',
        'designer_id'             => 'integer',
        'designer_meter_price' => 'float',
        'design_commission'    => 'float',
        'production_status'    => 'string',
        'sale_type'            => 'string',
        'print_item_codes'     => 'boolean',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($sale) {
            // توليد معرف الوصول الآمن غير القابل للتخمين
            if (empty($sale->uuid)) {
                $sale->uuid = (string) Str::uuid();
            }

            if (empty($sale->status)) {
                $sale->status = self::STATUS_CONFIRMED;
            }

            if (empty($sale->source)) {
                $sale->source = self::SOURCE_WEB;
            }

            $documentCode = $sale->invoice_type === 'return'
                ? Sequence::MODEL_SALES_RETURN
                : Sequence::MODEL_SALES_INVOICE;

            $generated = app(SequenceService::class)->generate(
                $documentCode,
                $sale->cost_center_id ? (int) $sale->cost_center_id : null,
                $sale->invoice_date
            );

            $sale->invoice_sequence = $generated['sequence'];
            $sale->invoice_number   = $generated['number'];
        });
    }

    /**
     * رابط استعراض الفاتورة المباشر للعميل عبر الواتساب
     */
    public function getPdfUrlAttribute(): ?string
    {
        return $this->uuid ? route('invoices.public.show', ['uuid' => $this->uuid]) : null;
    }

    public function parentInvoice(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'parent_id');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(Sale::class, 'parent_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class, 'sale_id');
    }

    /**
     * جدول أقساط ودفعات السداد المجدولة لهذه الفاتورة (إن وُجدت)
     */
    public function installments(): HasMany
    {
        return $this->hasMany(SaleInstallment::class, 'sale_id')
            ->orderBy('installment_number');
    }

    /**
     * سندات القبض المستهدفة لهذه الفاتورة تحديداً (تحصيلات المناديب المرتبطة بها)
     */
    public function targetedVouchers(): HasMany
    {
        return $this->hasMany(Voucher::class, 'target_sale_id');
    }

    /**
     * سجل حركات التحصيل المرتبطة بأقساط هذه الفاتورة
     */
    public function installmentPayments(): HasMany
    {
        return $this->hasMany(SaleInstallmentPayment::class, 'sale_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'cost_center_id');
    }

    public function treasury(): BelongsTo
    {
        return $this->belongsTo(Treasury::class, 'treasury_id');
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(Bank::class, 'bank_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * مندوب المبيعات المرتبط بالفاتورة كمندوب إصدار/بيع (اختياري)
     */
    public function salesRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class, 'sales_representative_id');
    }

    /**
     * مندوب التحصيل الفوري المرتبط بالجزء النقدي/البنكي المدفوع داخل الفاتورة (اختياري)
     */
    public function collectionRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class, 'collection_representative_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * المستخدم الذي اعتمد ورحّل الفاتورة
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isConfirmed(): bool
    {
        return ($this->status ?? self::STATUS_CONFIRMED) === self::STATUS_CONFIRMED;
    }

    public function scopeConfirmed($query)
    {
        return $query->where($this->getTable() . '.status', self::STATUS_CONFIRMED);
    }

    public function scopeDraft($query)
    {
        return $query->where($this->getTable() . '.status', self::STATUS_DRAFT);
    }

    /**
     * ربط الفاتورة بالمصمم المسؤول من جدول المستخدمين
     */
    public function designer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'designer_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    /**
     * فلترة الفواتير ديناميكياً حسب النوع (indoor / outdoor)
     */
    public function scopeOfSaleType($query, string $type)
    {
        return $query->where('sale_type', $type);
    }

    /**
     * جلب الفواتير الداخلية فقط
     */
    public function scopeIndoor($query)
    {
        return $query->where('sale_type', 'indoor');
    }

    /**
     * جلب الفواتير الخارجية فقط
     */
    public function scopeOutdoor($query)
    {
        return $query->where('sale_type', 'outdoor');
    }
}