<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasFactory, Notifiable, SoftDeletes, HasRoles, HasApiTokens;

    protected string $guard_name = 'api';

    private ?bool $managesItemPrices = null;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'full_name',
        'username',
        'email',
        'phone',
        'password',
        'must_change_password',
        'type',
        'store_id',
        'treasury_id',
        'bank_id',
        'cost_center_id',
        'sales_representative_id',
        'employee_id',
        'price_list_id',
        'stock_control',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at'       => 'datetime',
            'password'                => 'hashed',
            'must_change_password'    => 'boolean',
            'cost_center_id'          => 'integer',
            'sales_representative_id' => 'integer',
            'employee_id'             => 'integer',
            'stock_control'           => 'boolean',
        ];
    }

    // =========================================================================
    // --- العلاقات المضافة لربط المستخدم بالمنظومة المالية والمخزنية ---
    // =========================================================================

    /**
     * المخزن المعين للمستخدم بشكل افتراضي
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    /**
     * الخزينة المعينة للمستخدم بشكل افتراضي
     */
    public function treasury(): BelongsTo
    {
        return $this->belongsTo(Treasury::class, 'treasury_id');
    }

    /**
     * البنك المعين للمستخدم بشكل افتراضي
     */
    public function bank(): BelongsTo
    {
        return $this->belongsTo(Bank::class, 'bank_id');
    }

    /**
     * مركز التكلفة المعين للمستخدم (null للمدير / المحاسب العام، وقيمة محددة لموظف الفرع)
     */
    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'cost_center_id');
    }

    /**
     * مندوب المبيعات المرتبط بحساب هذا المستخدم (اختياري للشركات التي تستخدم المناديب)
     */
    public function salesRepresentative(): BelongsTo
    {
        return $this->belongsTo(SalesRepresentative::class, 'sales_representative_id');
    }

    /**
     * ملف الموظف المرتبط بالمستخدم (اختياري) لعرض كشف حسابه الشخصي فقط
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    /**
     * فئة سعر البيع الافتراضية للمستخدم (اختيارية)
     */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class, 'price_list_id');
    }

    /**
     * تعيين كلمة مرور مؤقتة من 6 أرقام تُغيَّر إجبارياً عند أول دخول، مع إنهاء كل جلسات المستخدم
     */
    public function resetToTemporaryPassword(): string
    {
        $temporaryPassword = (string) random_int(100000, 999999);

        $this->update([
            'password'             => $temporaryPassword,
            'must_change_password' => true,
        ]);
        $this->tokens()->delete();

        return $temporaryPassword;
    }

    /**
     * إنهاء جلسات المستخدم الأخرى مع إبقاء جلسته الحالية
     */
    public function revokeOtherTokens(): void
    {
        $currentToken = $this->currentAccessToken();
        $otherTokens  = $this->tokens();

        if ($currentToken instanceof PersonalAccessToken) {
            $otherTokens->whereKeyNot($currentToken->getKey());
        }

        $otherTokens->delete();
    }

    /**
     * توحيد صيغة رقم هاتف الواتساب إلى أرقام دولية فقط بدون + أو 00
     */
    public static function normalizePhoneNumber(?string $raw): string
    {
        if ($raw === null || trim($raw) === '') {
            return '';
        }

        $withoutDomain = (string) strtok($raw, '@');
        $withoutDevice = (string) strtok($withoutDomain, ':');
        $digits        = (string) preg_replace('/[^0-9]/', '', $withoutDevice);

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return $digits;
    }

    /**
     * إرجاع معرف مركز التكلفة المقيّد به المستخدم إن وُجد (للعزل الأمني في القراءة والكتابة)
     */
    public function scopedCostCenterId(): ?int
    {
        return !empty($this->cost_center_id) ? (int) $this->cost_center_id : null;
    }

    /**
     * إرجاع معرف المخزن المقيّد به المستخدم إن وُجد
     */
    public function scopedStoreId(): ?int
    {
        return !empty($this->store_id) ? (int) $this->store_id : null;
    }

    /**
     * إرجاع معرف فئة سعر البيع المرتبط بها المستخدم إن وُجدت
     */
    public function scopedPriceListId(): ?int
    {
        return !empty($this->price_list_id) ? (int) $this->price_list_id : null;
    }

    /**
     * هل يعمل المستخدم على شاشات تكتب أسعار البيع؟ يحتاج هؤلاء للأسعار الأصلية كاملة
     * حتى لا يُحفظ سعر فئته مكان السعر الأساسي للصنف.
     */
    public function managesItemPrices(): bool
    {
        return $this->managesItemPrices ??= $this->canAny([
            'item.create', 'item.update',
            'purchase.create', 'purchase.draft', 'purchase.confirm', 'purchase.update',
            'pricing.bulk-reprice', 'pricing.rollback',
        ]);
    }

    /**
     * إرجاع معرف الخزينة المقيّد بها المستخدم إن وُجدت
     */
    public function scopedTreasuryId(): ?int
    {
        return !empty($this->treasury_id) ? (int) $this->treasury_id : null;
    }

    /**
     * إرجاع معرف البنك المقيّد به المستخدم إن وُجد
     */
    public function scopedBankId(): ?int
    {
        return !empty($this->bank_id) ? (int) $this->bank_id : null;
    }

    /**
     * إرجاع معرف مركز التكلفة الافتراضي للمستخدم بشرط أن يكون قائماً ونشطاً وطرفياً
     */
    public function resolveDefaultCostCenterId(): ?int
    {
        if (empty($this->cost_center_id)) {
            return null;
        }

        $costCenter = $this->relationLoaded('costCenter')
            ? $this->costCenter
            : CostCenter::find($this->cost_center_id);

        if (!$costCenter || !$costCenter->is_active || $costCenter->hasChildren()) {
            return null;
        }

        return (int) $costCenter->id;
    }

    /**
     * جلب جميع القيود اليومية وسندات الصرف والقبض التي أنشأها هذا المستخدم
     */
    public function journalEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class, 'user_id');
    }

    /**
     * جلب جميع الحركات المخزنية (وارد، صادر، تحويل، جرد) التي نفذها هذا المستخدم
     */
    public function itemMovements(): HasMany
    {
        return $this->hasMany(ItemMovement::class, 'user_id');
    }
}