<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إنشاء جدول تشغيلات الأصناف وتواريخ الصلاحية (Item Batches)
     */
    public function up(): void
    {
        Schema::create('item_batches', function (Blueprint $table) {
            $table->id();

            // الربط بالصنف والمستودع والمورد
            $table->foreignId('item_id')
                ->constrained('items')
                ->cascadeOnDelete();

            $table->foreignId('store_id')
                ->constrained('stores')
                ->cascadeOnDelete();

            $table->foreignId('supplier_id')
                ->nullable()
                ->constrained('suppliers')
                ->nullOnDelete();

            // بيانات التشغيلة والصلاحية (إلزامية لمنع التكرار الصامت وضمان دقة فرز FEFO)
            $table->string('batch_number', 100);
            $table->date('expiry_date');

            // الرصيد الحي بالوحدة الأساسية للصنف وتكلفة التوريد المرجعية
            $table->decimal('current_quantity', 15, 4)->default(0.0000);
            $table->decimal('unit_cost', 15, 4)->default(0.0000);

            // حالة تفعيل التشغيلة وملاحظات إضافية
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();

            $table->timestamps();
            $table->softDeletes();

            // قيد تفرد لدمج الشحنات المتطابقة لنفس الصنف والمخزن ورقم الباتش وتاريخ الصلاحية
            $table->unique(
                ['item_id', 'store_id', 'batch_number', 'expiry_date'],
                'item_batches_unique_lot'
            );

            // فهرس مركب لتسريع استعلامات الصرف حسب الأقرب انتهاءً للصلاحية (FEFO)
            $table->index(
                ['item_id', 'store_id', 'is_active', 'expiry_date', 'id'],
                'item_batches_fefo_idx'
            );

            // فهرس لتسريع تقارير وتنبيهات انتهاء الصلاحية على مستوى المخازن
            $table->index(
                ['store_id', 'expiry_date'],
                'item_batches_store_expiry_idx'
            );
        });
    }

    /**
     * التراجع عن إنشاء الجدول
     */
    public function down(): void
    {
        Schema::dropIfExists('item_batches');
    }
};