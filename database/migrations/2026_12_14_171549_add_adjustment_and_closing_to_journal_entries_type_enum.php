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
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `journal_entries` MODIFY COLUMN `type` ENUM('journal', 'receipt', 'payment', 'opening_balance', 'adjustment', 'closing') NOT NULL DEFAULT 'journal'");
            return;
        }

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->enum('type', ['journal', 'receipt', 'payment', 'opening_balance', 'adjustment', 'closing'])->default('journal')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE `journal_entries` MODIFY COLUMN `type` ENUM('journal', 'receipt', 'payment', 'opening_balance') NOT NULL DEFAULT 'journal'");
            return;
        }

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->enum('type', ['journal', 'receipt', 'payment', 'opening_balance'])->default('journal')->change();
        });
    }
};
