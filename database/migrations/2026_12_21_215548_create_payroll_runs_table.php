<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إنشاء جدول ترحيلات الرواتب الشهرية
     */
    public function up(): void
    {
        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();

            // الشهر المرحّل بصيغة YYYY-MM (بدون unique لإتاحة إعادة الترحيل بعد الإلغاء الناعم)
            $table->string('period', 7)->index();
            $table->date('run_date');
            $table->decimal('total_amount', 15, 2)->default(0.00);

            // القيد المحاسبي الناتج عن الترحيل (محمي من الحذف المباشر)
            $table->foreignId('journal_entry_id')
                ->nullable()
                ->constrained('journal_entries')
                ->restrictOnDelete();

            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * التراجع عن الهجرة
     */
    public function down(): void
    {
        Schema::dropIfExists('payroll_runs');
    }
};
