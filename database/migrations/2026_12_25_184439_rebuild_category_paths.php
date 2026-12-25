<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * إعادة حساب مسارات التصنيفات من parent_id لتصحيح فروع التصنيفات التي نُقلت سابقاً.
     * تعدّل عمود path فقط وللصفوف الخاطئة وحدها، ويمكن تكرارها بأمان.
     */
    public function up(): void
    {
        $categories = DB::table('categories')->get(['id', 'parent_id', 'path']);
        $childrenByParent = $categories->whereNotNull('parent_id')->groupBy('parent_id');

        DB::transaction(function () use ($categories, $childrenByParent) {
            // البدء من التصنيفات الرئيسية نزولاً؛ أي حلقة مغلقة قديمة لا يمكن الوصول إليها من الجذور فتبقى كما هي
            $queue = $categories->whereNull('parent_id')->map(fn ($root) => [$root, ''])->values()->all();

            for ($i = 0; $i < count($queue); $i++) {
                [$category, $parentPath] = $queue[$i];
                $path = $parentPath . $category->id . '/';

                if ($category->path !== $path) {
                    DB::table('categories')->where('id', $category->id)->update(['path' => $path]);
                }

                foreach ($childrenByParent->get($category->id, collect()) as $child) {
                    $queue[] = [$child, $path];
                }
            }
        });
    }

    /**
     * تصحيح بيانات لا يُعكس: المسارات القديمة الخاطئة لا قيمة لاسترجاعها.
     */
    public function down(): void
    {
        //
    }
};
