<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إنشاء جدول ربط سندات القبض بالأقساط المسددة (يدعم السداد الجزئي وتغطية عدة أقساط بسند واحد)
     */
    public function up(): void
    {
        Schema::create('sale_installment_payments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('sale_installment_id')
                ->constrained('sale_installments')
                ->cascadeOnDelete();

            $table->foreignId('voucher_id')
                ->constrained('vouchers')
                ->cascadeOnDelete();

            $table->foreignId('sale_id')
                ->constrained('sales')
                ->cascadeOnDelete();

            $table->foreignId('customer_id')
                ->constrained('customers')
                ->cascadeOnDelete();

            // المبلغ المخصص من سند القبض لتسوية هذا القسط تحديداً
            $table->decimal('amount', 15, 2);
            $table->date('payment_date');
            $table->string('notes', 500)->nullable();

            $table->timestamps();
            $table->softDeletes();

            // فهارس لتسريع عكس التسويات عند تعديل أو حذف السند وعرض سجل مدفوعات القسط
            $table->index(['voucher_id'], 'idx_installment_payments_voucher');
            $table->index(['sale_installment_id'], 'idx_installment_payments_installment');
        });
    }

    /**
     * التراجع عن الهجرة وحذف الجدول
     */
    public function down(): void
    {
        Schema::dropIfExists('sale_installment_payments');
    }
};