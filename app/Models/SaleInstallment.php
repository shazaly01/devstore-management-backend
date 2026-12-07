<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SaleInstallment extends Model
{
    use HasFactory, SoftDeletes;

    // ثوابت حالات القسط لتوحيد المنطق المحاسبي والتشغيلي في النظام
    public const STATUS_PENDING   = 'pending';
    public const STATUS_PARTIAL   = 'partial';
    public const STATUS_PAID      = 'paid';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'sale_id',
        'customer_id',
        'installment_number',
        'label',
        'due_date',
        'amount',
        'paid_amount',
        'returned_amount',
        'remaining_amount',
        'status',
        'paid_at',
        'notes',
    ];

    protected $casts = [
        'sale_id'            => 'integer',
        'customer_id'        => 'integer',
        'installment_number' => 'integer',
        'due_date'           => 'date',
        'amount'             => 'float',
        'paid_amount'        => 'float',
        'returned_amount'    => 'float',
        'remaining_amount'   => 'float',
        'paid_at'            => 'datetime',
    ];

    /**
     * ارتباط القسط بفاتورة المبيعات الأصلية
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    /**
     * ارتباط القسط بالعميل المدين
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * حركات التحصيل وسندات القبض المرتبطة بتسوية هذا القسط
     */
    public function payments(): HasMany
    {
        return $this->hasMany(SaleInstallmentPayment::class, 'sale_installment_id');
    }

    /**
     * الأقساط المفتوحة التي لا يزال عليها رصيد متبقٍ للتحصيل
     */
    public function scopeUnpaid($query)
    {
        return $query->whereIn('status', [self::STATUS_PENDING, self::STATUS_PARTIAL])
            ->where('remaining_amount', '>', 0.009);
    }

    /**
     * الأقساط المستحقة اليوم (أو في تاريخ محدد)
     */
    public function scopeDueToday($query, ?string $date = null)
    {
        $targetDate = $date ?? Carbon::today()->toDateString();

        return $query->unpaid()->whereDate('due_date', $targetDate);
    }

    /**
     * الأقساط المتأخرة التي تجاوزت تاريخ استحقاقها ولم تُسدَّد بالكامل
     */
    public function scopeOverdue($query, ?string $date = null)
    {
        $referenceDate = $date ?? Carbon::today()->toDateString();

        return $query->unpaid()->whereDate('due_date', '<', $referenceDate);
    }

    /**
     * الأقساط القادمة بعد اليوم أو ضمن نطاق زمني محدد
     */
    public function scopeUpcoming($query, ?string $fromDate = null, ?string $toDate = null)
    {
        $startAfter = $fromDate ?? Carbon::today()->toDateString();

        $query->unpaid()->whereDate('due_date', '>', $startAfter);

        if ($toDate !== null) {
            $query->whereDate('due_date', '<=', $toDate);
        }

        return $query;
    }

    /**
     * تحديد ما إذا كان القسط متأخراً عن السداد حتى تاريخ اليوم
     */
    public function getIsOverdueAttribute(): bool
    {
        if (!in_array($this->status, [self::STATUS_PENDING, self::STATUS_PARTIAL], true)) {
            return false;
        }

        if ((float) $this->remaining_amount <= 0.009 || !$this->due_date) {
            return false;
        }

        return $this->due_date->lt(Carbon::today());
    }

    /**
     * احتساب عدد أيام التأخير (0 إذا لم يكن متأخراً)
     */
    public function getOverdueDaysAttribute(): int
    {
        if (!$this->is_overdue) {
            return 0;
        }

        return (int) $this->due_date->diffInDays(Carbon::today());
    }

    /**
     * التسمية العربية لحالة القسط للعرض في الواجهات والتقارير
     */
    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING   => 'قيد الانتظار',
            self::STATUS_PARTIAL   => 'مسدد جزئياً',
            self::STATUS_PAID      => 'مسدد بالكامل',
            self::STATUS_CANCELLED => 'ملغي',
            default                => (string) $this->status,
        };
    }
}