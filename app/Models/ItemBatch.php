<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ItemBatch extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'item_batches';

    protected $fillable = [
        'item_id',
        'store_id',
        'supplier_id',
        'batch_number',
        'expiry_date',
        'current_quantity',
        'unit_cost',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'item_id'          => 'integer',
        'store_id'         => 'integer',
        'supplier_id'      => 'integer',
        'expiry_date'      => 'date',
        'current_quantity' => 'float',
        'unit_cost'        => 'float',
        'is_active'        => 'boolean',
    ];

    /**
     * توحيد صيغة رقم التشغيلة تلقائياً عند الكتابة (إزالة المسافات الزائدة وتحويل الأحرف إلى كبيرة)
     * لمنع تكرار نفس التشغيلة بسبب اختلاف الكتابة.
     */
    protected function batchNumber(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => $value !== null ? self::normalizeBatchNumber($value) : null,
        );
    }

    /**
     * دالة مساعدة لتطبيع رقم التشغيلة قبل الحفظ أو البحث
     */
    public static function normalizeBatchNumber(string $batchNumber): string
    {
        return mb_strtoupper(trim($batchNumber), 'UTF-8');
    }

    // =========================================================================
    // --- العلاقات (Relationships) ---
    // =========================================================================

    /**
     * الصنف التابع له هذا الباتش
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'item_id');
    }

    /**
     * المستودع المتواجد به هذا الباتش
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    /**
     * المورد / الشركة المصنعة المورّدة لهذا الباتش (اختياري)
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    /**
     * سجل الحركات المخزنية التي تمت على هذا الباتش
     */
    public function movements(): HasMany
    {
        return $this->hasMany(ItemMovement::class, 'item_batch_id');
    }

    /**
     * تخصيصات البيع والمرتجعات المرتبطة بهذا الباتش
     */
    public function saleAllocations(): HasMany
    {
        return $this->hasMany(SaleItemBatch::class, 'item_batch_id');
    }

    // =========================================================================
    // --- نطاقات الاستعلام (Query Scopes) ---
    // =========================================================================

    /**
     * الباتشات المفعّلة فقط
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * الباتشات المفعّلة والتي يتوفر بها رصيد أكبر من صفر (مع مراعاة هامش الكسور العشرية)
     */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where('current_quantity', '>', 0.0001);
    }

    /**
     * الباتشات السارية (غير منتهية الصلاحية) مقارنة بتاريخ مرجعي (افتراضياً اليوم)
     */
    public function scopeNotExpired(Builder $query, ?string $referenceDate = null): Builder
    {
        $date = $referenceDate
            ? Carbon::parse($referenceDate)->toDateString()
            : Carbon::today()->toDateString();

        return $query->whereDate('expiry_date', '>=', $date);
    }

    /**
     * الباتشات منتهية الصلاحية
     */
    public function scopeExpired(Builder $query, ?string $referenceDate = null): Builder
    {
        $date = $referenceDate
            ? Carbon::parse($referenceDate)->toDateString()
            : Carbon::today()->toDateString();

        return $query->whereDate('expiry_date', '<', $date);
    }

    /**
     * الباتشات التي ستنتهي صلاحيتها خلال عدد أيام محدد (افتراضياً 90 يوماً)
     */
    public function scopeExpiringSoon(Builder $query, int $days = 90, ?string $referenceDate = null): Builder
    {
        $start = $referenceDate
            ? Carbon::parse($referenceDate)->startOfDay()
            : Carbon::today()->startOfDay();

        $end = $start->copy()->addDays(max(0, $days))->endOfDay();

        return $query->whereDate('expiry_date', '>=', $start->toDateString())
            ->whereDate('expiry_date', '<=', $end->toDateString());
    }

    /**
     * الترتيب القياسي للصرف حسب الأقرب انتهاءً للصلاحية (FEFO: First Expired, First Out)
     */
    public function scopeFefoOrder(Builder $query): Builder
    {
        return $query->orderBy('expiry_date', 'asc')
            ->orderBy('id', 'asc');
    }

    // =========================================================================
    // --- دوال التحقق والحالة (Helper Methods) ---
    // =========================================================================

    /**
     * التحقق مما إذا كانت صلاحية الباتش منتهية
     */
    public function isExpired(?string $referenceDate = null): bool
    {
        if (!$this->expiry_date) {
            return false;
        }

        $ref = $referenceDate
            ? Carbon::parse($referenceDate)->startOfDay()
            : Carbon::today()->startOfDay();

        return $this->expiry_date->copy()->startOfDay()->lt($ref);
    }

    /**
     * احتساب عدد الأيام المتبقية لانتهاء الصلاحية (قيمة سالبة تعني أنه منتهٍ)
     */
    public function daysUntilExpiry(?string $referenceDate = null): int
    {
        if (!$this->expiry_date) {
            return 0;
        }

        $ref = $referenceDate
            ? Carbon::parse($referenceDate)->startOfDay()
            : Carbon::today()->startOfDay();

        return (int) $ref->diffInDays($this->expiry_date->copy()->startOfDay(), false);
    }

    /**
     * تحديد الحالة النصية لصلاحية الباتش (expired / expiring_soon / valid)
     */
    public function getExpiryStatus(int $warningDays = 90, ?string $referenceDate = null): string
    {
        $daysLeft = $this->daysUntilExpiry($referenceDate);

        if ($daysLeft < 0) {
            return 'expired';
        }

        if ($daysLeft <= max(0, $warningDays)) {
            return 'expiring_soon';
        }

        return 'valid';
    }
}