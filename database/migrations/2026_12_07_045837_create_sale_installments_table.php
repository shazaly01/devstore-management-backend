<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إنشاء جدول أقساط وجدولة سداد فواتير المبيعات الآجلة
     */
    public function up(): void
    {
        Schema::create('sale_installments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('sale_id')
                ->constrained('sales')
                ->cascadeOnDelete();

            $table->foreignId('customer_id')
                ->constrained('customers')
                ->cascadeOnDelete();

            // رقم تسلسل القسط داخل الفاتورة (1, 2, 3...) وتسميته للطباعة (Pay 1, Pay 2...)
            $table->unsignedSmallInteger('installment_number');
            $table->string('label', 50);

            // تاريخ استحقاق القسط
            $table->date('due_date');

            // القيم المالية للقسط بدقة عشرية مطابقة لجدول الفواتير والقيود
            $table->decimal('amount', 15, 2);
            $table->decimal('paid_amount', 15, 2)->default(0.00);
            $table->decimal('returned_amount', 15, 2)->default(0.00);
            $table->decimal('remaining_amount', 15, 2);

            // حالة القسط: pending (قيد الانتظار), partial (مسدد جزئياً), paid (مسدد بالكامل), cancelled (ملغي)
            $table->string('status', 20)->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->string('notes', 500)->nullable();

            $table->timestamps();
            $table->softDeletes();

            // فهارس لتسريع استعلامات مستحقات اليوم والمتأخرات وتقرير المديونية الأسبوعي
            $table->index(['status', 'due_date'], 'idx_sale_installments_status_due_date');
            $table->index(['customer_id', 'status'], 'idx_sale_installments_customer_status');
            $table->index(['sale_id', 'installment_number'], 'idx_sale_installments_sale_seq');
        });
    }

    /**
     * التراجع عن الهجرة وحذف الجدول
     */
    public function down(): void
    {
        Schema::dropIfExists('sale_installments');
    }
};