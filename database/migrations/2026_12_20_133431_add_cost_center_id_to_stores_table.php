<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة ربط اختياري بمركز التكلفة على جدول المخازن دون التأثير على المخازن القديمة
     */
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            if (!Schema::hasColumn('stores', 'cost_center_id')) {
                $table->foreignId('cost_center_id')
                    ->nullable()
                    ->after('account_id')
                    ->constrained('cost_centers')
                    ->nullOnDelete();
            }
        });
    }

    /**
     * التراجع الآمن عن عمود مركز التكلفة من جدول المخازن
     */
    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            if (Schema::hasColumn('stores', 'cost_center_id')) {
                $table->dropConstrainedForeignId('cost_center_id');
            }
        });
    }
};
