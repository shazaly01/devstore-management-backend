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
        $tables = [
            'journal_entry_lines' => 'account_id',
            'vouchers'            => 'account_id',
            'sales'               => 'store_id',
            'purchases'           => 'store_id',
        ];

        foreach ($tables as $tableName => $afterColumn) {
            if (Schema::hasTable($tableName) && !Schema::hasColumn($tableName, 'cost_center_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($afterColumn) {
                    $table->foreignId('cost_center_id')
                        ->nullable()
                        ->after($afterColumn)
                        ->constrained('cost_centers')
                        ->nullOnDelete();
                });
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $tables = [
            'purchases',
            'sales',
            'vouchers',
            'journal_entry_lines',
        ];

        foreach ($tables as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'cost_center_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropConstrainedForeignId('cost_center_id');
                });
            }
        }
    }
};
