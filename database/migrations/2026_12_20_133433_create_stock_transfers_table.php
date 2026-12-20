<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إنشاء جدول مستندات التحويل بين المخازن (Stock Transfers)
     */
    public function up(): void
    {
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();

            // الرقم التسلسلي الفريد للمستند (مثال: TRF-2026-00001 أو BR1-TRF-2026-00001)
            $table->string('transfer_number')->unique();
            $table->date('transfer_date');

            // المخزن المُرسل والمخزن المستلم
            $table->foreignId('from_store_id')
                ->constrained('stores')
                ->restrictOnDelete();
            $table->foreignId('to_store_id')
                ->constrained('stores')
                ->restrictOnDelete();

            // لقطة مراكز التكلفة المستنتجة تلقائياً من بطاقة المخزنين (اختيارية للعملاء القدامى)
            $table->foreignId('from_cost_center_id')
                ->nullable()
                ->constrained('cost_centers')
                ->nullOnDelete();
            $table->foreignId('to_cost_center_id')
                ->nullable()
                ->constrained('cost_centers')
                ->nullOnDelete();

            // حالة المستند: draft (مسودة) أو confirmed (مؤكد ومرحّل)
            $table->string('status', 20)
                ->default('confirmed')
                ->comment('حالة التحويل: draft (مسودة) أو confirmed (مؤكد ومرحّل)');

            // إجمالي قيمة التحويل بالتكلفة فقط (بدون أي هامش ربح)
            $table->decimal('total_cost', 15, 2)->default(0.00);
            $table->text('notes')->nullable();

            // الربط بالقيد المحاسبي المولد عند الاعتماد فقط
            $table->foreignId('journal_entry_id')
                ->nullable()
                ->constrained('journal_entries')
                ->nullOnDelete();

            // تتبع المنشئ والمعتمد
            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->foreignId('confirmed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            // الفهارس لتحسين أداء الفلترة والتقارير
            $table->index('transfer_date');
            $table->index('status');
            $table->index('from_store_id');
            $table->index('to_store_id');
            $table->index('from_cost_center_id');
            $table->index('to_cost_center_id');
        });
    }

    /**
     * التراجع عن إنشاء الجدول
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_transfers');
    }
};
