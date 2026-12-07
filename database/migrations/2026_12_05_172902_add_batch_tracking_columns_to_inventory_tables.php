<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة أعمدة تتبع التشغيلات وتواريخ الصلاحية بشكل اختياري للجداول القائمة
     */
    public function up(): void
    {
        // 1. جدول دليل الأصناف: تفعيل/تعطيل تتبع الباتش على مستوى كل صنف
        Schema::table('items', function (Blueprint $table) {
            if (!Schema::hasColumn('items', 'track_batches')) {
                $table->boolean('track_batches')
                    ->default(true)
                    ->after('is_composite');
            }
        });

        // 2. جدول دفتر حركات المخزون: ربط الحركة بالتشغيلة وحفظ لقطة ثابتة لها
        Schema::table('item_movements', function (Blueprint $table) {
            if (!Schema::hasColumn('item_movements', 'item_batch_id')) {
                $table->foreignId('item_batch_id')
                    ->nullable()
                    ->after('item_unit_id')
                    ->constrained('item_batches')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn('item_movements', 'batch_number')) {
                $table->string('batch_number', 100)
                    ->nullable()
                    ->after('item_batch_id');
            }

            if (!Schema::hasColumn('item_movements', 'expiry_date')) {
                $table->date('expiry_date')
                    ->nullable()
                    ->after('batch_number');
            }

            $table->index(['item_batch_id', 'created_at'], 'item_movements_batch_date_idx');
        });

        // 3. جدول سطور المشتريات (حقل expiry_date موجود مسبقاً في هذا الجدول)
        Schema::table('purchase_items', function (Blueprint $table) {
            if (!Schema::hasColumn('purchase_items', 'item_batch_id')) {
                $table->foreignId('item_batch_id')
                    ->nullable()
                    ->after('item_unit_id')
                    ->constrained('item_batches')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn('purchase_items', 'batch_number')) {
                $table->string('batch_number', 100)
                    ->nullable()
                    ->after('item_batch_id');
            }

            if (!Schema::hasColumn('purchase_items', 'expiry_date')) {
                $table->date('expiry_date')
                    ->nullable()
                    ->after('batch_number');
            }
        });

        // 4. جدول سطور بضاعة أول المدة
        Schema::table('opening_stock_items', function (Blueprint $table) {
            if (!Schema::hasColumn('opening_stock_items', 'item_batch_id')) {
                $table->foreignId('item_batch_id')
                    ->nullable()
                    ->after('item_unit_id')
                    ->constrained('item_batches')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn('opening_stock_items', 'batch_number')) {
                $table->string('batch_number', 100)
                    ->nullable()
                    ->after('item_batch_id');
            }

            if (!Schema::hasColumn('opening_stock_items', 'expiry_date')) {
                $table->date('expiry_date')
                    ->nullable()
                    ->after('batch_number');
            }
        });

        // 5. جدول سطور التسويات الجردية
        Schema::table('stock_adjustment_items', function (Blueprint $table) {
            if (!Schema::hasColumn('stock_adjustment_items', 'item_batch_id')) {
                $table->foreignId('item_batch_id')
                    ->nullable()
                    ->after('item_unit_id')
                    ->constrained('item_batches')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn('stock_adjustment_items', 'batch_number')) {
                $table->string('batch_number', 100)
                    ->nullable()
                    ->after('item_batch_id');
            }

            if (!Schema::hasColumn('stock_adjustment_items', 'expiry_date')) {
                $table->date('expiry_date')
                    ->nullable()
                    ->after('batch_number');
            }
        });

        // 6. جدول سطور المبيعات والمرتجعات (للتحديد اليدوي والمرجع السريع بجانب sale_item_batches)
        Schema::table('sale_items', function (Blueprint $table) {
            if (!Schema::hasColumn('sale_items', 'item_batch_id')) {
                $table->foreignId('item_batch_id')
                    ->nullable()
                    ->after('item_unit_id')
                    ->constrained('item_batches')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn('sale_items', 'batch_number')) {
                $table->string('batch_number', 100)
                    ->nullable()
                    ->after('item_batch_id');
            }

            if (!Schema::hasColumn('sale_items', 'expiry_date')) {
                $table->date('expiry_date')
                    ->nullable()
                    ->after('batch_number');
            }
        });
    }

    /**
     * التراجع الآمن عن الأعمدة المضافة فقط دون المساس بالأعمدة الأصلية
     */
    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            if (Schema::hasColumn('sale_items', 'item_batch_id')) {
                $table->dropConstrainedForeignId('item_batch_id');
            }
            if (Schema::hasColumn('sale_items', 'batch_number')) {
                $table->dropColumn('batch_number');
            }
            if (Schema::hasColumn('sale_items', 'expiry_date')) {
                $table->dropColumn('expiry_date');
            }
        });

        Schema::table('stock_adjustment_items', function (Blueprint $table) {
            if (Schema::hasColumn('stock_adjustment_items', 'item_batch_id')) {
                $table->dropConstrainedForeignId('item_batch_id');
            }
            if (Schema::hasColumn('stock_adjustment_items', 'batch_number')) {
                $table->dropColumn('batch_number');
            }
            if (Schema::hasColumn('stock_adjustment_items', 'expiry_date')) {
                $table->dropColumn('expiry_date');
            }
        });

        Schema::table('opening_stock_items', function (Blueprint $table) {
            if (Schema::hasColumn('opening_stock_items', 'item_batch_id')) {
                $table->dropConstrainedForeignId('item_batch_id');
            }
            if (Schema::hasColumn('opening_stock_items', 'batch_number')) {
                $table->dropColumn('batch_number');
            }
            if (Schema::hasColumn('opening_stock_items', 'expiry_date')) {
                $table->dropColumn('expiry_date');
            }
        });

        Schema::table('purchase_items', function (Blueprint $table) {
            if (Schema::hasColumn('purchase_items', 'item_batch_id')) {
                $table->dropConstrainedForeignId('item_batch_id');
            }
            if (Schema::hasColumn('purchase_items', 'batch_number')) {
                $table->dropColumn('batch_number');
            }
        });

        Schema::table('item_movements', function (Blueprint $table) {
            $table->dropIndex('item_movements_batch_date_idx');

            if (Schema::hasColumn('item_movements', 'item_batch_id')) {
                $table->dropConstrainedForeignId('item_batch_id');
            }
            if (Schema::hasColumn('item_movements', 'batch_number')) {
                $table->dropColumn('batch_number');
            }
            if (Schema::hasColumn('item_movements', 'expiry_date')) {
                $table->dropColumn('expiry_date');
            }
        });

        Schema::table('items', function (Blueprint $table) {
            if (Schema::hasColumn('items', 'track_batches')) {
                $table->dropColumn('track_batches');
            }
        });
    }
};