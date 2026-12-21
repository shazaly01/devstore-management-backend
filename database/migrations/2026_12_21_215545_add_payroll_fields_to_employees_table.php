<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة حقول الرواتب والبيانات الأساسية للموظفين
     */
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('national_id', 50)->nullable()->unique()->after('email');
            $table->decimal('basic_salary', 15, 2)->default(0.00)->after('job_title');
            $table->date('hire_date')->nullable()->after('basic_salary');

            // الفرع / مركز التكلفة الافتراضي الذي يُحمَّل عليه مصروف راتب الموظف
            $table->foreignId('cost_center_id')
                ->nullable()
                ->after('account_id')
                ->constrained('cost_centers')
                ->nullOnDelete();

            $table->text('notes')->nullable()->after('is_active');
        });
    }

    /**
     * التراجع عن الهجرة
     */
    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cost_center_id');
            $table->dropUnique(['national_id']);
            $table->dropColumn(['national_id', 'basic_salary', 'hire_date', 'notes']);
        });
    }
};
