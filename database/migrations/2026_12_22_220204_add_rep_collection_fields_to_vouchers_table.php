<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * حقول تحصيل المندوب في السندات:
     * - uuid: منع تكرار المسودة عند إعادة الإرسال من الجوال (Idempotency)
     * - source: مصدر إنشاء السند (web / rep_app) لتمييز تحصيلات المناديب
     * - target_sale_id: الفاتورة التي حصّل عنها المندوب لتُسدَّد أقساطها هي فقط عند التأكيد
     */
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            if (!Schema::hasColumn('vouchers', 'uuid')) {
                $table->uuid('uuid')->nullable()->unique()->after('id');
            }

            if (!Schema::hasColumn('vouchers', 'source')) {
                $table->string('source', 20)
                    ->default('web')
                    ->index()
                    ->after('status')
                    ->comment('مصدر إنشاء السند: web أو rep_app');
            }

            if (!Schema::hasColumn('vouchers', 'target_sale_id')) {
                $table->foreignId('target_sale_id')
                    ->nullable()
                    ->after('sub_ledger_id')
                    ->constrained('sales')
                    ->nullOnDelete();
            }
        });
    }

    /**
     * التراجع الآمن عن حقول تحصيل المندوب
     */
    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            if (Schema::hasColumn('vouchers', 'target_sale_id')) {
                $table->dropConstrainedForeignId('target_sale_id');
            }

            if (Schema::hasColumn('vouchers', 'source')) {
                $table->dropIndex(['source']);
                $table->dropColumn('source');
            }

            if (Schema::hasColumn('vouchers', 'uuid')) {
                $table->dropUnique(['uuid']);
                $table->dropColumn('uuid');
            }
        });
    }
};
