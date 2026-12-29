<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Employee extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'phone',
        'email',
        'national_id',
        'job_title',
        'basic_salary',
        'hire_date',
        'account_id',
        'cost_center_id',
        'customer_id',
        'opening_balance',
        'current_balance',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'basic_salary'    => 'decimal:2',
        'hire_date'       => 'date',
        'opening_balance' => 'decimal:2',
        'current_balance' => 'decimal:2',
        'is_active'       => 'boolean',
    ];

    /**
     * الحساب الحاكم المرتبط بجدول الموظفين في شجرة الحسابات
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    /**
     * الفرع / مركز التكلفة الافتراضي الذي يُحمَّل عليه مصروف راتب الموظف
     */
    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'cost_center_id');
    }

    /**
     * العميل المرتبط بالموظف لتسجيل مشترياته الشخصية آجلاً (تُخصم من راتبه عند ترحيل الرواتب)
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * الحركات المالية المتعددة الأشكال (Polymorphic Sub-Ledger Lines) الخاصة بالموظف
     */
    public function journalLines(): MorphMany
    {
        return $this->morphMany(JournalEntryLine::class, 'sub_ledger');
    }

    /**
     * سندات الصرف والقبض الموجهة للموظف كحساب مساعد
     */
    public function vouchers(): MorphMany
    {
        return $this->morphMany(Voucher::class, 'sub_ledger');
    }

    /**
     * أسطر ترحيلات الرواتب الخاصة بالموظف
     */
    public function payrollLines(): HasMany
    {
        return $this->hasMany(PayrollRunLine::class, 'employee_id');
    }

    /**
     * حسابات المستخدمين المرتبطة بالموظف (مستخدم نشط واحد كحد أقصى، يُفرض عبر التحقق في Form Requests)
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'employee_id');
    }

    /**
     * الصافي المتوقع للموظف بعد ترحيل راتبه: رصيده الحالي + الراتب − مشترياته.
     * المعادلة الوحيدة المعتمدة في معاينة الترحيل وقائمة الموظفين وكشف الحساب (موجب = له، سالب = عليه).
     */
    public function netAfterPayroll(float $salary, float $purchases): float
    {
        return round((float) $this->current_balance + $salary - $purchases, 2);
    }

    /**
     * فلترة الموظفين النشطين فقط
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
