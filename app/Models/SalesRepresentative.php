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

    public const CODE_PREFIX = 'REP-';
    public const CODE_PAD_LENGTH = 3;

    protected $fillable = [
        'code',
        'name',
        'phone',
        'email',
        'territory',
        'commission_rate',
        'sales_commission_rate',
        'account_id',
        'opening_balance',
        'current_balance',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'commission_rate'       => 'decimal:2',
        'sales_commission_rate' => 'decimal:2',
        'account_id'            => 'integer',
        'opening_balance'       => 'decimal:2',
        'current_balance'       => 'decimal:2',
        'is_active'             => 'boolean',
    ];

    /**
     * توليد كود المندوب التسلسلي التالي تلقائياً (مثل: REP-001)
     * يشمل السجلات المحذوفة منطقياً لتفادي تعارض قيد unique،
     * ويُفترض استدعاؤه داخل معاملة مقفلة لمنع تعارض الإدخال المتزامن.
     */
    public static function generateNextCode(): string
    {
        $prefix = self::CODE_PREFIX;
        $codes = static::withTrashed()
            ->where('code', 'like', $prefix . '%')
            ->pluck('code');

        $maxNumber = 0;
        $pattern = '/^' . preg_quote($prefix, '/') . '(\d+)$/i';

        foreach ($codes as $code) {
            if (preg_match($pattern, (string) $code, $matches)) {
                $number = (int) $matches[1];
                if ($number > $maxNumber) {
                    $maxNumber = $number;
                }
            }
        }

        $nextNumber = $maxNumber + 1;

        return $prefix . str_pad((string) $nextNumber, self::CODE_PAD_LENGTH, '0', STR_PAD_LEFT);
    }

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
     * فواتير المبيعات والمرتجعات المرتبطة بهذا المندوب (كمندوب بيع/إصدار)
     */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class, 'sales_representative_id');
    }

    /**
     * فواتير المبيعات والمرتجعات التي قام هذا المندوب بالتحصيل الفوري فيها
     */
    public function collectedSales(): HasMany
    {
        return $this->hasMany(Sale::class, 'collection_representative_id');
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
