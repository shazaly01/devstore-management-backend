<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة ربط المندوب (nullable + nullOnDelete) وحقول لقطة العمولة للجداول التشغيلية
     */
    public function up(): void
    {
        if (Schema::hasTable('customers') && !Schema::hasColumn('customers', 'sales_representative_id')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->foreignId('sales_representative_id')
                    ->nullable()
                    ->after('price_list_id')
                    ->constrained('sales_representatives')
                    ->nullOnDelete();
            });
        }

        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                if (!Schema::hasColumn('sales', 'sales_representative_id')) {
                    $table->foreignId('sales_representative_id')
                        ->nullable()
                        ->after('customer_id')
                        ->constrained('sales_representatives')
                        ->nullOnDelete();
                }

                if (!Schema::hasColumn('sales', 'commission_rate')) {
                    $table->decimal('commission_rate', 5, 2)
                        ->nullable()
                        ->after('sales_representative_id');
                }

                if (!Schema::hasColumn('sales', 'commission_amount')) {
                    $table->decimal('commission_amount', 15, 2)
                        ->default(0.00)
                        ->after('commission_rate');
                }
            });
        }

        if (Schema::hasTable('vouchers')) {
            Schema::table('vouchers', function (Blueprint $table) {
                if (!Schema::hasColumn('vouchers', 'sales_representative_id')) {
                    $table->foreignId('sales_representative_id')
                        ->nullable()
                        ->after('cost_center_id')
                        ->constrained('sales_representatives')
                        ->nullOnDelete();
                }

                if (!Schema::hasColumn('vouchers', 'commission_rate')) {
                    $table->decimal('commission_rate', 5, 2)
                        ->nullable()
                        ->after('sales_representative_id');
                }

                if (!Schema::hasColumn('vouchers', 'commission_amount')) {
                    $table->decimal('commission_amount', 15, 2)
                        ->default(0.00)
                        ->after('commission_rate');
                }
            });
        }
    }

    /**
     * التراجع عن الهجرة بأمان
     */
    public function down(): void
    {
        if (Schema::hasTable('vouchers')) {
            Schema::table('vouchers', function (Blueprint $table) {
                if (Schema::hasColumn('vouchers', 'commission_amount')) {
                    $table->dropColumn('commission_amount');
                }
                if (Schema::hasColumn('vouchers', 'commission_rate')) {
                    $table->dropColumn('commission_rate');
                }
                if (Schema::hasColumn('vouchers', 'sales_representative_id')) {
                    $table->dropConstrainedForeignId('sales_representative_id');
                }
            });
        }

        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                if (Schema::hasColumn('sales', 'commission_amount')) {
                    $table->dropColumn('commission_amount');
                }
                if (Schema::hasColumn('sales', 'commission_rate')) {
                    $table->dropColumn('commission_rate');
                }
                if (Schema::hasColumn('sales', 'sales_representative_id')) {
                    $table->dropConstrainedForeignId('sales_representative_id');
                }
            });
        }

        if (Schema::hasTable('customers') && Schema::hasColumn('customers', 'sales_representative_id')) {
            Schema::table('customers', function (Blueprint $table) {
                $table->dropConstrainedForeignId('sales_representative_id');
            });
        }
    }
};
