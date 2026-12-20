<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة حقول دورة المسودة والاعتماد لجدولي بضاعة أول المدة والتسويات الجردية ولقطة الجرد اللحظية
     */
    public function up(): void
    {
        // 1. جدول بضاعة أول المدة (opening_stocks)
        Schema::table('opening_stocks', function (Blueprint $table) {
            if (!Schema::hasColumn('opening_stocks', 'status')) {
                $table->string('status', 20)
                    ->default('confirmed')
                    ->index()
                    ->after('opening_date')
                    ->comment('حالة المستند: draft (مسودة جرد) أو confirmed (مؤكد ومرحّل)');
            }

            if (!Schema::hasColumn('opening_stocks', 'confirmed_by')) {
                $table->foreignId('confirmed_by')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn('opening_stocks', 'confirmed_at')) {
                $table->timestamp('confirmed_at')
                    ->nullable()
                    ->after('confirmed_by');
            }
        });

        // 2. جدول التسويات الجردية (stock_adjustments)
        Schema::table('stock_adjustments', function (Blueprint $table) {
            if (!Schema::hasColumn('stock_adjustments', 'status')) {
                $table->string('status', 20)
                    ->default('confirmed')
                    ->index()
                    ->after('adjustment_date')
                    ->comment('حالة المستند: draft (مسودة جرد) أو confirmed (مؤكد ومرحّل)');
            }

            if (!Schema::hasColumn('stock_adjustments', 'confirmed_by')) {
                $table->foreignId('confirmed_by')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn('stock_adjustments', 'confirmed_at')) {
                $table->timestamp('confirmed_at')
                    ->nullable()
                    ->after('confirmed_by');
            }
        });

        // 3. جدول سطور التسويات الجردية (stock_adjustment_items) لحفظ لقطة الرصيد وقت العدّ
        Schema::table('stock_adjustment_items', function (Blueprint $table) {
            if (!Schema::hasColumn('stock_adjustment_items', 'snapshot_book_quantity')) {
                $table->decimal('snapshot_book_quantity', 15, 4)
                    ->nullable()
                    ->after('book_quantity')
                    ->comment('لقطة الرصيد الدفتري لحظة عدّ الصنف بالوحدة المحددة لكشف الحركات أثناء الجرد');
            }

            if (!Schema::hasColumn('stock_adjustment_items', 'counted_at')) {
                $table->timestamp('counted_at')
                    ->nullable()
                    ->after('unit_cost')
                    ->comment('تاريخ ووقت آخر عدّ فعلي للصنف ضمن مسودة الجرد');
            }
        });
    }

    /**
     * التراجع الآمن عن الحقول المضافة فقط
     */
    public function down(): void
    {
        Schema::table('stock_adjustment_items', function (Blueprint $table) {
            if (Schema::hasColumn('stock_adjustment_items', 'counted_at')) {
                $table->dropColumn('counted_at');
            }

            if (Schema::hasColumn('stock_adjustment_items', 'snapshot_book_quantity')) {
                $table->dropColumn('snapshot_book_quantity');
            }
        });

        Schema::table('stock_adjustments', function (Blueprint $table) {
            if (Schema::hasColumn('stock_adjustments', 'confirmed_at')) {
                $table->dropColumn('confirmed_at');
            }

            if (Schema::hasColumn('stock_adjustments', 'confirmed_by')) {
                $table->dropConstrainedForeignId('confirmed_by');
            }

            if (Schema::hasColumn('stock_adjustments', 'status')) {
                $table->dropIndex(['status']);
                $table->dropColumn('status');
            }
        });

        Schema::table('opening_stocks', function (Blueprint $table) {
            if (Schema::hasColumn('opening_stocks', 'confirmed_at')) {
                $table->dropColumn('confirmed_at');
            }

            if (Schema::hasColumn('opening_stocks', 'confirmed_by')) {
                $table->dropConstrainedForeignId('confirmed_by');
            }

            if (Schema::hasColumn('opening_stocks', 'status')) {
                $table->dropIndex(['status']);
                $table->dropColumn('status');
            }
        });
    }
};
