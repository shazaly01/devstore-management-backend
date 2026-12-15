<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إنشاء جدول مناديب المبيعات (كحساب مساعد Sub-Ledger مرتبط بحساب 2105)
     */
    public function up(): void
    {
        Schema::create('sales_representatives', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->string('phone', 50)->nullable();
            $table->string('email')->nullable();
            $table->string('territory')->nullable()->index();
            $table->decimal('commission_rate', 5, 2)->default(0.00);

            // الربط بالحساب الحاكم الإجمالي لذمم ومستحقات مناديب المبيعات (2105)
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();

            // أرصدة الأستاذ المساعد (Sub-Ledger) لمتابعة العمولات المستحقة أو المديونية
            $table->decimal('opening_balance', 15, 2)->default(0.00);
            $table->decimal('current_balance', 15, 2)->default(0.00);

            $table->boolean('is_active')->default(true)->index();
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
        Schema::dropIfExists('sales_representatives');
    }
};
