<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * خيارا الفاتورة الحرارية لكل مخزن: طباعة الترويسة، والسماح بطباعة أكواد الأصناف بدل أسمائها.
     * القيم الافتراضية تُبقي المخازن القائمة على سلوكها الحالي
     */
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            if (!Schema::hasColumn('stores', 'thermal_header_enabled')) {
                $table->boolean('thermal_header_enabled')
                    ->default(true)
                    ->after('default_to_largest_unit')
                    ->comment('طباعة ترويسة المنشأة في الفاتورة الحرارية لهذا المخزن');
            }

            if (!Schema::hasColumn('stores', 'barcode_invoice_enabled')) {
                $table->boolean('barcode_invoice_enabled')
                    ->default(false)
                    ->after('thermal_header_enabled')
                    ->comment('إتاحة خيار الفاتورة الحرارية بالباركود بدل اسم الصنف في شاشة البيع');
            }
        });
    }

    /**
     * التراجع الآمن عن خياري الفاتورة الحرارية
     */
    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            foreach (['barcode_invoice_enabled', 'thermal_header_enabled'] as $column) {
                if (Schema::hasColumn('stores', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
