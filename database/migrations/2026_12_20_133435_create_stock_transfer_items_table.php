<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إنشاء جدول تفاصيل أصناف سند التحويل المخزني (Stock Transfer Items)
     */
    public function up(): void
    {
        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();

            $table->foreignId('stock_transfer_id')
                ->constrained('stock_transfers')
                ->cascadeOnDelete();

            $table->foreignId('item_id')
                ->constrained('items')
                ->restrictOnDelete();

            $table->foreignId('item_unit_id')
                ->constrained('item_units')
                ->restrictOnDelete();

            // اختياري: يُستخدم عند تحديد تشغيلة بعينها يدوياً للأصناف الخاضعة للباتشات
            $table->foreignId('item_batch_id')
                ->nullable()
                ->constrained('item_batches')
                ->nullOnDelete();

            $table->string('batch_number', 100)->nullable();
            $table->date('expiry_date')->nullable();

            // الكميات ومعامل التحويل والتكلفة المرجعية للسطر
            $table->decimal('quantity', 15, 4);
            $table->decimal('unit_factor', 15, 4)->default(1.0000);
            $table->decimal('base_quantity', 15, 4);
            $table->decimal('unit_cost', 15, 4)->default(0.0000);
            $table->decimal('total_cost', 15, 2)->default(0.00);

            $table->timestamps();

            $table->index('stock_transfer_id', 'st_items_transfer_id_idx');
            $table->index('item_id', 'st_items_item_id_idx');
            $table->index('item_unit_id', 'st_items_item_unit_id_idx');
        });
    }

    /**
     * التراجع عن إنشاء الجدول
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_items');
    }
};
