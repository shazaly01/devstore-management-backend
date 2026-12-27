<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ربط اختياري للمستخدم بفئة سعر واحدة. القيمة الفارغة تعني بقاء التسعير كما هو (حسب العميل ثم السعر الأساسي)
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'price_list_id')) {
                $table->foreignId('price_list_id')
                    ->nullable()
                    ->after('sales_representative_id')
                    ->comment('فئة سعر البيع الافتراضية للمستخدم')
                    ->constrained('price_lists')
                    ->nullOnDelete();
            }
        });
    }

    /**
     * التراجع عن ربط المستخدم بفئة السعر
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'price_list_id')) {
                $table->dropConstrainedForeignId('price_list_id');
            }
        });
    }
};
