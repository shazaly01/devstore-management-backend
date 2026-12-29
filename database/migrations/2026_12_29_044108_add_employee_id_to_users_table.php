<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ربط اختياري للمستخدم بملف موظف واحد ليرى كشف حسابه الشخصي فقط. القيمة الفارغة لا تغيّر شيئاً للمستخدم
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'employee_id')) {
                // بدون unique على مستوى قاعدة البيانات حتى لا يمنع المستخدم المحذوف ناعماً إعادة ربط الموظف؛
                // التفرد بين المستخدمين غير المحذوفين يُفرض عبر التحقق في Form Requests
                $table->foreignId('employee_id')
                    ->nullable()
                    ->after('sales_representative_id')
                    ->comment('الموظف المرتبط بالمستخدم لعرض كشف حسابه الشخصي')
                    ->constrained('employees')
                    ->nullOnDelete();
            }
        });
    }

    /**
     * التراجع عن ربط المستخدم بالموظف
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'employee_id')) {
                $table->dropConstrainedForeignId('employee_id');
            }
        });
    }
};
