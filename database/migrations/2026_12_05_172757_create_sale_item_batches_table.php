<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إنشاء جدول تخصيصات التشغيلات لسطور المبيعات والمرتجعات (Sale Item Batches)
     */
    public function up(): void
    {
        Schema::create('sale_item_batches', function (Blueprint $table) {
            $table->id();

            // الربط برأس الفاتورة وسطر الصنف والتشغيلة المصروفة/المرتجعة
            $table->foreignId('sale_id')
                ->constrained('sales')
                ->cascadeOnDelete();

            $table->foreignId('sale_item_id')
                ->constrained('sale_items')
                ->cascadeOnDelete();

            $table->foreignId('item_batch_id')
                ->constrained('item_batches')
                ->restrictOnDelete();

            // لقطات ثابتة (Snapshots) لحماية الفواتير المطبوعة والتاريخية
            $table->string('batch_number', 100);
            $table->date('expiry_date');

            // الكمية بالوحدة المباعة، معامل التحويل، والكمية بالوحدة الأساسية
            $table->decimal('quantity', 15, 4);
            $table->decimal('unit_factor', 15, 4)->default(1.0000);
            $table->decimal('base_quantity', 15, 4);

            $table->timestamps();
            $table->softDeletes();

            // فهارس لتسريع التحقق من المرتجعات وتحديث الفواتير
            $table->index(['sale_id', 'item_batch_id'], 'sale_item_batches_sale_lot_idx');
            $table->index(['sale_item_id'], 'sale_item_batches_item_idx');
        });
    }

    /**
     * التراجع عن إنشاء الجدول
     */
    public function down(): void
    {
        Schema::dropIfExists('sale_item_batches');
    }
};