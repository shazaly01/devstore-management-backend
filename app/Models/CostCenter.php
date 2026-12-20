<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CostCenter extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'parent_id',
        'code',
        'name',
        'description',
        'is_active',
    ];

    protected $casts = [
        'parent_id' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * مركز التكلفة الأب (null للمراكز الرئيسية في المستوى الأول)
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'parent_id');
    }

    /**
     * مراكز التكلفة الفرعية المباشرة
     */
    public function children(): HasMany
    {
        return $this->hasMany(CostCenter::class, 'parent_id')->orderBy('code');
    }

    /**
     * تحميل الفروع الشجرية بشكل متداخل لجميع المستويات
     */
    public function childrenRecursive(): HasMany
    {
        return $this->children()->with('childrenRecursive');
    }

    /**
     * أسطر القيود اليومية المرتبطة بمركز التكلفة
     */
    public function journalLines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class, 'cost_center_id');
    }

    /**
     * السندات المالية المرتبطة بمركز التكلفة
     */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class, 'cost_center_id');
    }

    /**
     * فواتير المبيعات المرتبطة بمركز التكلفة
     */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class, 'cost_center_id');
    }

    /**
     * فواتير المشتريات المرتبطة بمركز التكلفة
     */
    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class, 'cost_center_id');
    }

    /**
     * المستخدمون المرتبطون بمركز التكلفة كمركز افتراضي
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'cost_center_id');
    }

    /**
     * المخازن المرتبطة بمركز التكلفة
     */
    public function stores(): HasMany
    {
        return $this->hasMany(Store::class, 'cost_center_id');
    }

    /**
     * سندات التحويل المخزني الصادرة من هذا المركز
     */
    public function outgoingStockTransfers(): HasMany
    {
        return $this->hasMany(StockTransfer::class, 'from_cost_center_id');
    }

    /**
     * سندات التحويل المخزني الواردة إلى هذا المركز
     */
    public function incomingStockTransfers(): HasMany
    {
        return $this->hasMany(StockTransfer::class, 'to_cost_center_id');
    }

    /**
     * التحقق من وجود مركز تكلفة طرفي نشط واحد على الأقل في النظام (لتفعيل الإلزام تلقائياً)
     */
    public static function hasActiveLeafCenters(): bool
    {
        return static::query()
            ->active()
            ->doesntHave('children')
            ->exists();
    }

    /**
     * نطاق مراكز التكلفة النشطة فقط
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * التحقق من وجود فروع تابعة لهذا المركز
     */
    public function hasChildren(): bool
    {
        return $this->children()->exists();
    }

    /**
     * التحقق من وجود حركات مالية أو مستندات أو مخازن مرتبطة بمركز التكلفة
     */
    public function hasLinkedTransactions(): bool
    {
        return $this->journalLines()->exists()
            || $this->vouchers()->exists()
            || $this->sales()->exists()
            || $this->purchases()->exists()
            || $this->stores()->exists()
            || $this->outgoingStockTransfers()->exists()
            || $this->incomingStockTransfers()->exists();
    }

    /**
     * إرجاع معرف هذا المركز ومعرفات جميع فروعه الأبناء شجرياً باستعلام واحد
     *
     * @return array<int, int>
     */
    public function getSelfAndDescendantIds(): array
    {
        $childrenByParent = static::query()
            ->select(['id', 'parent_id'])
            ->get()
            ->groupBy('parent_id');

        $ids = [];
        $visited = [];
        $queue = [(int) $this->id];

        while (!empty($queue)) {
            $currentId = array_shift($queue);
            if (isset($visited[$currentId])) {
                continue;
            }

            $visited[$currentId] = true;
            $ids[] = $currentId;

            foreach ($childrenByParent->get($currentId, collect()) as $child) {
                $childId = (int) $child->id;
                if (!isset($visited[$childId])) {
                    $queue[] = $childId;
                }
            }
        }

        return $ids;
    }
}
