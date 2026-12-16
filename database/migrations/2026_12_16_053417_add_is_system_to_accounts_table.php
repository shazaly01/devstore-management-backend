<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            if (!Schema::hasColumn('accounts', 'is_system')) {
                $table->boolean('is_system')
                    ->default(false)
                    ->after('type')
                    ->comment('حساب قياسي مثبت من هيكل النظام يمنع تعديله أو حذفه');
            }
        });

        // وسم كافة الحسابات القياسية الـ 36 المعرّفة في FinancialStructureSeeder كحسابات نظامية محمية
        $standardSystemCodes = [
            // المستوى الأول
            '1', '2', '3', '4',
            // المستوى الثاني
            '11', '12', '21', '22', '31', '32', '41', '42',
            // المستوى الثالث (الأصول)
            '1101', '1102', '1103', '1104', '1105', '1106',
            '1201', '1202',
            // المستوى الثالث (الالتزامات وحقوق الملكية)
            '2101', '2102', '2103', '2104', '2105',
            '2201', '2202', '2203',
            // المستوى الثالث (الإيرادات)
            '3101', '3201',
            // المستوى الثالث (المصروفات والتكلفة)
            '4101', '4102', '4103', '4104', '4105', '4201',
        ];

        DB::table('accounts')
            ->whereIn('code', $standardSystemCodes)
            ->orWhere('type', 'system')
            ->update(['is_system' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            if (Schema::hasColumn('accounts', 'is_system')) {
                $table->dropColumn('is_system');
            }
        });
    }
};
