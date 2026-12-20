<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة نسبة عمولة عمل الفاتورة (البيع) للمناديب وحقول عمولة البيع ومندوب التحصيل الفوري في جدول الفواتير
     */
    public function up(): void
    {
        if (Schema::hasTable('sales_representatives') && !Schema::hasColumn('sales_representatives', 'sales_commission_rate')) {
            Schema::table('sales_representatives', function (Blueprint $table) {
                $table->decimal('sales_commission_rate', 5, 2)
                    ->default(0.00)
                    ->after('commission_rate');
            });
        }

        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                if (!Schema::hasColumn('sales', 'sales_commission_rate')) {
                    $table->decimal('sales_commission_rate', 5, 2)
                        ->nullable()
                        ->after('sales_representative_id');
                }

                if (!Schema::hasColumn('sales', 'sales_commission_amount')) {
                    $table->decimal('sales_commission_amount', 15, 2)
                        ->default(0.00)
                        ->after('sales_commission_rate');
                }

                if (!Schema::hasColumn('sales', 'collection_representative_id')) {
                    $table->foreignId('collection_representative_id')
                        ->nullable()
                        ->after('sales_commission_amount')
                        ->constrained('sales_representatives')
                        ->nullOnDelete();
                }
            });

            // تعبئة آمنة لمندوب التحصيل الفوري للفواتير القديمة التي ارتبطت بمندوب وتحصيل/عمولة سابقة فقط
            // (لا تمس أي فاتورة لعملاء بدون مناديب ولا أي فاتورة آجلة بدون تحصيل)
            if (
                Schema::hasColumn('sales', 'sales_representative_id')
                && Schema::hasColumn('sales', 'collection_representative_id')
            ) {
                DB::table('sales')
                    ->whereNotNull('sales_representative_id')
                    ->whereNull('collection_representative_id')
                    ->where(function ($query) {
                        $query->where('commission_amount', '>', 0)
                            ->orWhereRaw('(cash_amount IS NOT NULL OR bank_amount IS NOT NULL) AND (COALESCE(cash_amount, 0) + COALESCE(bank_amount, 0)) > 0')
                            ->orWhere(function ($sub) {
                                $sub->whereNull('cash_amount')
                                    ->whereNull('bank_amount')
                                    ->whereIn('payment_type', ['cash', 'card']);
                            });
                    })
                    ->update([
                        'collection_representative_id' => DB::raw('sales_representative_id'),
                    ]);
            }
        }
    }

    /**
     * التراجع الآمن عن الهجرة
     */
    public function down(): void
    {
        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                if (Schema::hasColumn('sales', 'collection_representative_id')) {
                    $table->dropConstrainedForeignId('collection_representative_id');
                }
                if (Schema::hasColumn('sales', 'sales_commission_amount')) {
                    $table->dropColumn('sales_commission_amount');
                }
                if (Schema::hasColumn('sales', 'sales_commission_rate')) {
                    $table->dropColumn('sales_commission_rate');
                }
            });
        }

        if (Schema::hasTable('sales_representatives') && Schema::hasColumn('sales_representatives', 'sales_commission_rate')) {
            Schema::table('sales_representatives', function (Blueprint $table) {
                $table->dropColumn('sales_commission_rate');
            });
        }
    }
};
