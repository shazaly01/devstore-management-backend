<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة حقول دورة المسودة والاعتماد لجدول السندات المالية بأمان تام لبيئة الإنتاج
     */
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            if (!Schema::hasColumn('vouchers', 'status')) {
                $table->string('status', 20)
                    ->default('confirmed')
                    ->index()
                    ->after('voucher_type')
                    ->comment('حالة السند: draft (مسودة) أو confirmed (مؤكد ومرحّل)');
            }

            if (!Schema::hasColumn('vouchers', 'auto_settle_installments')) {
                $table->boolean('auto_settle_installments')
                    ->default(false)
                    ->after('notes');
            }

            if (!Schema::hasColumn('vouchers', 'confirmed_by')) {
                $table->foreignId('confirmed_by')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn('vouchers', 'confirmed_at')) {
                $table->timestamp('confirmed_at')
                    ->nullable()
                    ->after('confirmed_by');
            }
        });
    }

    /**
     * التراجع عن الهجرة بأمان
     */
    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            if (Schema::hasColumn('vouchers', 'confirmed_at')) {
                $table->dropColumn('confirmed_at');
            }

            if (Schema::hasColumn('vouchers', 'confirmed_by')) {
                $table->dropConstrainedForeignId('confirmed_by');
            }

            if (Schema::hasColumn('vouchers', 'auto_settle_installments')) {
                $table->dropColumn('auto_settle_installments');
            }

            if (Schema::hasColumn('vouchers', 'status')) {
                $table->dropIndex(['status']);
                $table->dropColumn('status');
            }
        });
    }
};
