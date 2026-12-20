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
        Schema::table('item_price_histories', function (Blueprint $table) {
            $table->decimal('old_profit_margin', 8, 2)->nullable()->after('new_cost');
            $table->decimal('new_profit_margin', 8, 2)->nullable()->after('old_profit_margin');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('item_price_histories', function (Blueprint $table) {
            $table->dropColumn(['old_profit_margin', 'new_profit_margin']);
        });
    }
};
