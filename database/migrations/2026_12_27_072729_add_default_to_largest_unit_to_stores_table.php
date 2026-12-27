<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة حقل اختياري يجعل أكبر وحدة للصنف هي الوحدة الافتراضية في مستندات المخزن
     * مع بقاء جميع الوحدات متاحة للاختيار ودون التأثير على أي مخزن قائم
     */
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            if (!Schema::hasColumn('stores', 'default_to_largest_unit')) {
                $table->boolean('default_to_largest_unit')
                    ->default(false)
                    ->after('wholesale_only')
                    ->comment('اقتراح أكبر وحدة (كرتونة) افتراضياً عند اختيار الصنف دون منع بقية الوحدات');
            }
        });
    }

    /**
     * التراجع الآمن عن عمود الوحدة الافتراضية الأكبر
     */
    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            if (Schema::hasColumn('stores', 'default_to_largest_unit')) {
                $table->dropColumn('default_to_largest_unit');
            }
        });
    }
};
