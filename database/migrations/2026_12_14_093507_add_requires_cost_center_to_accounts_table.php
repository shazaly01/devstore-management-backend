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
        Schema::table('accounts', function (Blueprint $table) {
            if (!Schema::hasColumn('accounts', 'requires_cost_center')) {
                $table->boolean('requires_cost_center')
                    ->default(false)
                    ->after('nature')
                    ->comment('إلزام تحديد مركز تكلفة عند الترحيل على هذا الحساب');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            if (Schema::hasColumn('accounts', 'requires_cost_center')) {
                $table->dropColumn('requires_cost_center');
            }
        });
    }
};
