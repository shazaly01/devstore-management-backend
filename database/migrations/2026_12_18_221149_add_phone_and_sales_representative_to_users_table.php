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
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'phone')) {
                $table->string('phone', 30)
                    ->nullable()
                    ->index()
                    ->after('email')
                    ->comment('رقم هاتف الواتساب بالصيغة الدولية لربط الموظف بصلاحياته في البوت');
            }

            if (!Schema::hasColumn('users', 'sales_representative_id')) {
                $table->foreignId('sales_representative_id')
                    ->nullable()
                    ->after('cost_center_id')
                    ->constrained('sales_representatives')
                    ->nullOnDelete();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'sales_representative_id')) {
                $table->dropConstrainedForeignId('sales_representative_id');
            }

            if (Schema::hasColumn('users', 'phone')) {
                $table->dropIndex(['phone']);
                $table->dropColumn('phone');
            }
        });
    }
};
