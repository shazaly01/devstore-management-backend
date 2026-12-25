<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Category extends Model
{
    use HasFactory,SoftDeletes;

    protected $fillable = [
        'parent_id',
        'name',
        'path',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * بوت مدمج (Model Boot) لإدارة حقل الـ path الشجري تلقائياً عند الإنشاء أو التعديل
     */
    protected static function boot()
    {
        parent::boot();

        // عند إنشاء تصنيف جديد
        static::created(function ($category) {
            $category->updatePath();
        });

        // عند تعديل تصنيف قائم (تحديث المسار إذا تغير الأب)
        static::updated(function ($category) {
            if ($category->isDirty('parent_id')) {
                $category->updatePath();
            }
        });
    }

    /**
     * دالة داخلية لتحديث المسار الشجري الذكي (Materialized Path) للتصنيف وجميع فروعه
     */
    public function updatePath(): void
    {
        if ($this->parent_id) {
            $parent = self::find($this->parent_id);
            $this->path = $parent ? $parent->path . $this->id . '/' : $this->id . '/';
        } else {
            $this->path = $this->id . '/';
        }

        // حفظ المسار بدون تشغيل الأحداث (Events) لتفادي الدوران اللانهائي
        $this->saveQuietly();

        $this->updateDescendantPaths();
    }

    /**
     * إعادة بناء مسارات الفروع بكل مستوياتها (بما فيها المحذوفة مؤقتاً) لأن مسار كل فرع يبدأ بمسار أبيه
     */
    private function updateDescendantPaths(): void
    {
        $descendantIds = array_slice($this->getSelfAndDescendantIds(), 1);
        if (empty($descendantIds)) {
            return;
        }

        $descendants = self::withTrashed()->whereKey($descendantIds)->get(['id', 'parent_id', 'path'])->keyBy('id');
        $paths = [(int) $this->id => $this->path];

        // المعرفات مرتبة من الأعلى للأسفل، فيكون مسار الأب محسوباً دائماً قبل أبنائه
        foreach ($descendantIds as $id) {
            $descendant = $descendants->get($id);
            $paths[$id] = $paths[(int) $descendant->parent_id] . $id . '/';

            if ($descendant->path !== $paths[$id]) {
                self::withTrashed()->whereKey($id)->update(['path' => $paths[$id]]);
            }
        }
    }

    /**
     * إرجاع معرف هذا التصنيف ومعرفات جميع فروعه مستوى بعد مستوى، اعتماداً على parent_id وليس على المسار
     *
     * @return array<int, int>
     */
    public function getSelfAndDescendantIds(): array
    {
        $childrenByParent = self::withTrashed()
            ->whereNotNull('parent_id')
            ->get(['id', 'parent_id'])
            ->groupBy('parent_id');

        $visited = [(int) $this->id => true];
        $queue = [(int) $this->id];

        for ($i = 0; $i < count($queue); $i++) {
            foreach ($childrenByParent->get($queue[$i], collect()) as $child) {
                $childId = (int) $child->id;
                if (!isset($visited[$childId])) {
                    $visited[$childId] = true;
                    $queue[] = $childId;
                }
            }
        }

        return $queue;
    }

    /**
     * علاقة التصنيف الأب (الانتماء)
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    /**
     * علاقة التصنيفات الأبناء المتفرعة (المستوى التالي فقط)
     */
    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    /**
     * علاقة الأصناف التابعة لهذا التصنيف مباشرة
     */
    public function items(): HasMany
    {
        return $this->hasMany(Item::class, 'category_id');
    }
}
