<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إنشاء جدول توزيعات التشغيلات الفعلية بين المخزن المُرسل والمستلم عند التحويل
     */
    public function up(): void
    {
        Schema::create('stock_transfer_item_batches', function (Blueprint $table) {
            $table->id();

            $table->foreignId('stock_transfer_id')
                ->constrained('stock_transfers')
                ->cascadeOnDelete();

            $table->foreignId('stock_transfer_item_id')
                ->constrained('stock_transfer_items')
                ->cascadeOnDelete();

            // التشغيلة المصدر في المخزن المُرسل والتشغيلة المقابلة في المخزن المستلم
            $table->foreignId('from_item_batch_id')
                ->constrained('item_batches')
                ->restrictOnDelete();

            $table->foreignId('to_item_batch_id')
                ->constrained('item_batches')
                ->restrictOnDelete();

            // لقطات ثابتة (Snapshots) لحماية السجل التاريخي والتقييم المالي
            $table->string('batch_number', 100);
            $table->date('expiry_date');

            $table->decimal('quantity', 15, 4);
            $table->decimal('unit_factor', 15, 4)->default(1.0000);
            $table->decimal('base_quantity', 15, 4);
            $table->decimal('unit_cost', 15, 4)->default(0.0000);

            $table->timestamps();
            $table->softDeletes();

            $table->index(['stock_transfer_id', 'from_item_batch_id'], 'stib_transfer_from_lot_idx');
            $table->index(['stock_transfer_id', 'to_item_batch_id'], 'stib_transfer_to_lot_idx');
            $table->index('stock_transfer_item_id', 'stib_item_idx');
        });
    }

    /**
     * التراجع عن إنشاء الجدول
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_item_batches');
    }
};
