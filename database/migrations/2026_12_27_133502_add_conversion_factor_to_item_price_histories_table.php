<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * حفظ معامل تحويل الوحدة الذي كانت الأسعار والتكاليف القديمة محسوبة عليه،
     * حتى يُمنع التراجع عن دفعة تغيّر معامل وحداتها بعدها. السجلات السابقة تبقى فارغة
     */
    public function up(): void
    {
        Schema::table('item_price_histories', function (Blueprint $table) {
            $table->decimal('conversion_factor', 12, 4)->nullable()->after('new_profit_margin');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('item_price_histories', function (Blueprint $table) {
            $table->dropColumn('conversion_factor');
        });
    }
};
