<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * علامة على الفاتورة: طباعة باركود الصنف بدل اسمه في الفاتورة الحرارية.
     * الفواتير القائمة تبقى بالأسماء
     */
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            if (!Schema::hasColumn('sales', 'print_item_codes')) {
                $table->boolean('print_item_codes')
                    ->default(false)
                    ->comment('طباعة باركود الصنف بدل اسمه في الفاتورة الحرارية');
            }
        });
    }

    /**
     * التراجع الآمن عن علامة الفاتورة بالباركود
     */
    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            if (Schema::hasColumn('sales', 'print_item_codes')) {
                $table->dropColumn('print_item_codes');
            }
        });
    }
};
