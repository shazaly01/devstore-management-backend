<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            if (!Schema::hasColumn('purchases', 'status')) {
                $table->string('status', 20)
                    ->default('confirmed')
                    ->index()
                    ->after('invoice_type')
                    ->comment('حالة الفاتورة: draft (مسودة) أو confirmed (مؤكدة ومرحلة)');
            }

            if (!Schema::hasColumn('purchases', 'update_pricing')) {
                $table->boolean('update_pricing')
                    ->default(true)
                    ->after('status')
                    ->comment('تحديد ما إذا كان حفظ/تأكيد الفاتورة يحدّث أسعار وهوامش الأصناف في الدليل');
            }

            if (!Schema::hasColumn('purchases', 'confirmed_by')) {
                $table->foreignId('confirmed_by')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn('purchases', 'confirmed_at')) {
                $table->timestamp('confirmed_at')
                    ->nullable()
                    ->after('confirmed_by');
            }
        });

        Schema::table('purchase_items', function (Blueprint $table) {
            if (!Schema::hasColumn('purchase_items', 'min_margin_percentage')) {
                $table->decimal('min_margin_percentage', 8, 2)
                    ->nullable()
                    ->after('profit_margin')
                    ->comment('أقل هامش ربح % مسموح به للصنف والمسجل في فاتورة المشتريات');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('purchase_items', function (Blueprint $table) {
            if (Schema::hasColumn('purchase_items', 'min_margin_percentage')) {
                $table->dropColumn('min_margin_percentage');
            }
        });

        Schema::table('purchases', function (Blueprint $table) {
            if (Schema::hasColumn('purchases', 'confirmed_at')) {
                $table->dropColumn('confirmed_at');
            }

            if (Schema::hasColumn('purchases', 'confirmed_by')) {
                $table->dropConstrainedForeignId('confirmed_by');
            }

            if (Schema::hasColumn('purchases', 'update_pricing')) {
                $table->dropColumn('update_pricing');
            }

            if (Schema::hasColumn('purchases', 'status')) {
                $table->dropIndex(['status']);
                $table->dropColumn('status');
            }
        });
    }
};