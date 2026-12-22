<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ربط الموظف بعميل (اختياري) لتسجيل مشترياته الشخصية آجلاً ثم خصمها من الراتب عند الترحيل
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            // بدون unique على مستوى قاعدة البيانات حتى لا يمنع الموظف المحذوف ناعماً إعادة ربط العميل؛
            // التفرد بين الموظفين غير المحذوفين يُفرض عبر التحقق في Form Requests
            $table->foreignId('customer_id')
                ->nullable()
                ->after('cost_center_id')
                ->constrained('customers')
                ->nullOnDelete();
        });
    }

    /**
     * التراجع عن الهجرة
     */
    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_id');
        });
    }
};
