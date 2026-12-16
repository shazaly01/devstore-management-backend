<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Account extends Model
{
    use HasFactory, SoftDeletes;

    // --- الثوابت: أكواد الحسابات السيادية والتشغيلية الثابتة في الشجرة ---
    public const CODE_TREASURY           = '1101'; // حساب الخزائن الرئيسي
    public const CODE_BANKS              = '1102'; // حساب البنوك الرئيسي
    public const CODE_CUSTOMERS          = '1103'; // حساب العملاء الإجمالي
    public const CODE_INVENTORY          = '1104'; // المخزون الرئيسي
    public const CODE_SUPPLIERS          = '2101'; // حساب الموردين الإجمالي

    // حسابات رأس المال المعتمدة للإقفال الافتتاحي المباشر بناءً على توجيهك المحاسبي
    public const CODE_PAID_CAPITAL       = '2201'; // حساب رأس المال المدفوع والمستثمر نقداً
    public const CODE_ASSET_CAPITAL      = '2202'; // حساب رأس مال الأصول الثابتة والمخزنية الافتتاحية
    public const CODE_RETAINED_EARNINGS  = '2203'; // حساب الأرباح والخسائر المرحلة / المبقاة المتراكمة

    public const CODE_INCOME             = '3101'; // حساب الإيرادات التشغيلية
    public const CODE_SURPLUS_INCOME     = '3201'; // أرباح وفروقات جرد المخازن
    public const CODE_EXPENSES           = '4101'; // حساب المصروفات التشغيلية
    public const CODE_SHORTAGE_EXPENSE   = '4102'; // خسائر ومصروفات عجز جرد الأصناف
    public const CODE_COGS               = '4201'; // حساب تكلفة البضاعة والسلع المباعة

    public const CODE_DESIGNERS_LEDGER   = '2103'; // حساب ذمم المصممين المستحقة (التزامات متداولة)
    public const CODE_DESIGN_EXPENSES    = '4103'; // حساب مصروف عمولات تصميم (مصروفات تشغيلية)

    // [ثوابت حسابات الموظفين الحاكمة المضافة]
    public const CODE_EMPLOYEE_LOANS     = '1106'; // حساب ذمم سلف الموظفين (أصول متداولة)
    public const CODE_EMPLOYEE_PAYROLL   = '2104'; // حساب مستحقات رواتب وأجور الموظفين (التزامات متداولة)
    public const CODE_EMPLOYEE_EXPENSES  = '4104'; // حساب مصروف الأجور والمرتبات (مصروفات تشغيلية)

    // [ثوابت حسابات مناديب المبيعات والعمولات]
    public const CODE_SALES_REPS_LEDGER      = '2105'; // حساب ذمم ومستحقات مناديب المبيعات الإجمالي (التزامات متداولة)
    public const CODE_SALES_REP_COMMISSIONS  = '4105'; // حساب مصروف عمولات مناديب المبيعات (مصروفات تشغيلية)

    // الحسابات الحاكمة للأستاذ المساعد (تُدار تفصيلاتها من شاشاتها المخصصة ويمنع التفريع اليدوي تحتها)
    public const CONTROL_ACCOUNT_CODES = [
        self::CODE_TREASURY,
        self::CODE_BANKS,
        self::CODE_CUSTOMERS,
        self::CODE_SUPPLIERS,
        self::CODE_EXPENSES,
        self::CODE_DESIGNERS_LEDGER,
        self::CODE_EMPLOYEE_LOANS,
        self::CODE_EMPLOYEE_PAYROLL,
        self::CODE_SALES_REPS_LEDGER,
    ];
    // -----------------------------------------------------------

    protected $fillable = [
        'parent_id',
        'name',
        'code',
        'type',
        'is_system',
        'nature',
        'requires_cost_center',
        'opening_balance',
        'current_balance',
    ];

    protected $casts = [
        'is_system'            => 'boolean',
        'requires_cost_center' => 'boolean',
        'opening_balance'      => 'decimal:2',
        'current_balance'      => 'decimal:2',
    ];

    /**
     * علاقة الحساب الأب (لأعلى الشجرة)
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'parent_id')->withDefault();
    }

    /**
     * علاقة الحسابات الأبناء (لتفريع الشجرة)
     */
    public function children(): HasMany
    {
        return $this->hasMany(Account::class, 'parent_id')->orderBy('code');
    }

    /**
     * تحميل الفروع الشجرية بشكل متداخل لجميع المستويات مع عدّاد القيود لتفادي N+1
     */
    public function childrenRecursive(): HasMany
    {
        return $this->children()
            ->withCount('journalLines')
            ->with('childrenRecursive');
    }

    /**
     * التحقق مما إذا كان الحساب قياسياً مثبتاً في هيكل النظام
     */
    public function isProtectedSystemAccount(): bool
    {
        return (bool) $this->is_system || $this->type === 'system';
    }

    /**
     * التحقق مما إذا كان الحساب حاكماً لأستاذ مساعد يُدار من شاشة مخصصة
     */
    public function isControlAccount(): bool
    {
        return in_array((string) $this->code, self::CONTROL_ACCOUNT_CODES, true);
    }

    /**
     * التحقق مما إذا كان الحساب مرتبطاً بأي كيان مساعد (خزينة، بنك، عميل، مورد، مصروف، مخزن، موظف، مندوب)
     */
    public function hasSubLedgerLinks(): bool
    {
        return $this->treasury()->exists()
            || $this->bank()->exists()
            || $this->customer()->exists()
            || $this->supplier()->exists()
            || $this->expense()->exists()
            || $this->store()->exists()
            || $this->employees()->exists()
            || $this->salesRepresentatives()->exists();
    }

    /**
     * توليد الكود المحاسبي التسلسلي التالي تلقائياً تحت حساب أب معين مع منع أي تكرار
     */
    public static function generateNextCode(self $parent): string
    {
        $parentCode = (string) $parent->code;
        $padLength = strlen($parentCode) === 1 ? 1 : 2;

        $existingCodes = self::withTrashed()
            ->where('parent_id', $parent->id)
            ->pluck('code');

        $maxSuffix = 0;
        foreach ($existingCodes as $code) {
            $codeStr = (string) $code;
            if (str_starts_with($codeStr, $parentCode)) {
                $suffix = substr($codeStr, strlen($parentCode));
                if ($suffix !== '' && ctype_digit($suffix)) {
                    $maxSuffix = max($maxSuffix, (int) $suffix);
                }
            }
        }

        $next = $maxSuffix + 1;
        do {
            $suffixStr = $padLength > 1
                ? str_pad((string) $next, $padLength, '0', STR_PAD_LEFT)
                : (string) $next;
            $candidate = $parentCode . $suffixStr;
            $next++;
        } while (self::withTrashed()->where('code', $candidate)->exists());

        return $candidate;
    }

    /**
     * استنتاج نوع الحساب الافتراضي المناسب بناءً على الحساب الأب
     */
    public static function inferDefaultTypeForParent(self $parent): string
    {
        $firstDigit = substr((string) $parent->code, 0, 1);

        if ($firstDigit === '3') {
            return 'income';
        }

        if ($firstDigit === '4') {
            return 'expense';
        }

        return ($parent->type && $parent->type !== 'system') ? $parent->type : 'normal';
    }

    /**
     * علاقة السطور الماليّة المرتبطة بهذا الحساب في دفتر اليومية
     */
    public function journalLines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class, 'account_id');
    }

    /**
     * الارتباط بالخزينة الفرعية إن وجدت
     */
    public function treasury(): HasOne
    {
        return $this->hasOne(Treasury::class, 'account_id');
    }

    /**
     * الارتباط بالبنك الفرعي إن وجد
     */
    public function bank(): HasOne
    {
        return $this->hasOne(Bank::class, 'account_id');
    }

    /**
     * الارتباط بالعميل إن وجد
     */
    public function customer(): HasOne
    {
        return $this->hasOne(Customer::class, 'account_id');
    }

    /**
     * الارتباط بالمورد إن وجد
     */
    public function supplier(): HasOne
    {
        return $this->hasOne(Supplier::class, 'account_id');
    }

    /**
     * الارتباط ببند المصروفات إن وجد
     */
    public function expense(): HasOne
    {
        return $this->hasOne(Expense::class, 'account_id');
    }

    /**
     * الارتباط بالمخزن الفرعي إن وجد
     */
    public function store(): HasOne
    {
        return $this->hasOne(Store::class, 'account_id');
    }

    /**
     * الموظفون المرتبطون بهذا الحساب الحاكم إن وجد
     */
    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class, 'account_id');
    }

    /**
     * مناديب المبيعات المرتبطون بهذا الحساب الحاكم إن وجد
     */
    public function salesRepresentatives(): HasMany
    {
        return $this->hasMany(SalesRepresentative::class, 'account_id');
    }
}
