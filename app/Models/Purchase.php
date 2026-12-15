<?php

namespace App\Models;

use App\Services\SequenceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Purchase extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_CONFIRMED = 'confirmed';

    protected $fillable = [
        'invoice_type',
        'status',           // حالة الفاتورة: draft (مسودة) أو confirmed (مؤكدة)
        'update_pricing',   // التحكم في تحديث أسعار وهوامش الأصناف في الدليل
        'invoice_sequence',
        'invoice_number',
        'parent_id',
        'store_id',
        'cost_center_id',
        'treasury_id',      // [تحديث مالي]: إدراج الحقل ماليّاً لقنوات الصرف النقدي فور الحفظ
        'bank_id',          // [تحديث مالي]: إدراج الحقل ماليّاً لقنوات الصرف الإلكتروني (الشبكة)
        'supplier_id',
        'currency_id',      // الارتباط بالعملة المعتمدة للفاتورة
        'exchange_rate',    // سعر صرف العملة مقابل الجنيه وقت الفاتورة
        'user_id',
        'confirmed_by',     // الموظف الذي اعتمد الفاتورة
        'confirmed_at',     // توقيت اعتماد الفاتورة
        'journal_entry_id', // لربط الفاتورة بقيدها المالي الناتج في اليومية العامة
        'invoice_date',
        'payment_type',
        'subtotal',
        'discount_amount',
        'tax_amount',
        'grand_total',
        'notes',
    ];

    protected $casts = [
        'update_pricing'   => 'boolean',
        'invoice_sequence' => 'integer',
        'cost_center_id'   => 'integer',
        'currency_id'      => 'integer',
        'exchange_rate'    => 'float',
        'confirmed_by'     => 'integer',
        'confirmed_at'     => 'datetime',
        'invoice_date'     => 'datetime',
        'subtotal'         => 'float',
        'discount_amount'  => 'float',
        'tax_amount'       => 'float',
        'grand_total'      => 'float',
    ];

    /**
     * بوت مدمج (Model Boot) لتوليد الرقم التلقائي النقي والمحمي عند الحفظ الفعلي
     */
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($purchase) {
            if (empty($purchase->status)) {
                $purchase->status = self::STATUS_CONFIRMED;
            }

            $documentCode = $purchase->invoice_type === 'return'
                ? Sequence::MODEL_PURCHASE_RETURN
                : Sequence::MODEL_PURCHASE_INVOICE;

            $generated = app(SequenceService::class)->generate(
                $documentCode,
                $purchase->cost_center_id ? (int) $purchase->cost_center_id : null,
                $purchase->invoice_date
            );

            $purchase->invoice_sequence = $generated['sequence'];
            $purchase->invoice_number   = $generated['number'];
        });
    }

    /**
     * التحقق مما إذا كانت الفاتورة في وضع المسودة
     */
    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    /**
     * التحقق مما إذا كانت الفاتورة مؤكدة ومرحّلة
     */
    public function isConfirmed(): bool
    {
        return $this->status === self::STATUS_CONFIRMED;
    }

    /**
     * ارتباط المرتجع بالفاتورة الأصلية (في حال كان المستند من نوع return)
     */
    public function parentInvoice(): BelongsTo
    {
        return $this->belongsTo(Purchase::class, 'parent_id');
    }

    /**
     * جلب كافة مستندات المردودات المرتبطة بهذه الفاتورة الأصلية
     */
    public function returns(): HasMany
    {
        return $this->hasMany(Purchase::class, 'parent_id');
    }

    /**
     * ارتباط الفاتورة بالسطور والتفاصيل الخاصة بالأصناف
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class, 'purchase_id');
    }

    /**
     * ارتباط الفاتورة بالعملة
     */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_id');
    }

    /**
     * ارتباط الفاتورة بالمستودع الذي تمت فيه الحركة
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    /**
     * ارتباط الفاتورة بمركز التكلفة (اختياري)
     */
    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'cost_center_id');
    }

    /**
     * [ارتباط مالي جديد]: ربط الفاتورة بالخزنة الصارفة للأموال النقدية
     */
    public function treasury(): BelongsTo
    {
        return $this->belongsTo(Treasury::class, 'treasury_id');
    }

    /**
     * [ارتباط مالي جديد]: ربط الفاتورة بالحساب البنكي الصارف للمشتريات الإلكترونية (الشبكة)
     */
    public function bank(): BelongsTo
    {
        return $this->belongsTo(Bank::class, 'bank_id');
    }

    /**
     * ارتباط الفاتورة بكيان المورد المستقل
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    /**
     * ارتباط الفاتورة بالموظف منشئ السجل
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * ارتباط الفاتورة بالموظف الذي قام باعتمادها وتأكيدها
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * ارتباط الفاتورة بالقيد المحاسبي الناتج عنها في دفتر اليومية
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}