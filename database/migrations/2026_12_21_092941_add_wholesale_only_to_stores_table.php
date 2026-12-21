<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة حقل اختياري لتحديد مخازن الجملة فقط دون التأثير على أي مخزن قائم
     */
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            if (!Schema::hasColumn('stores', 'wholesale_only')) {
                $table->boolean('wholesale_only')
                    ->default(false)
                    ->after('is_active')
                    ->comment('تقييد العرض والتعامل بأكبر وحدة قياس (كرتونة/جملة) فقط داخل هذا المخزن');
            }
        });
    }

    /**
     * التراجع الآمن عن عمود مخزن الجملة فقط
     */
    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            if (Schema::hasColumn('stores', 'wholesale_only')) {
                $table->dropColumn('wholesale_only');
            }
        });
    }
};
