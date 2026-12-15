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
        Schema::table('fiscal_years', function (Blueprint $table) {
            if (!Schema::hasColumn('fiscal_years', 'closing_journal_entry_id')) {
                $table->foreignId('closing_journal_entry_id')
                    ->nullable()
                    ->after('closed_by')
                    ->constrained('journal_entries')
                    ->nullOnDelete();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('fiscal_years', function (Blueprint $table) {
            if (Schema::hasColumn('fiscal_years', 'closing_journal_entry_id')) {
                $table->dropConstrainedForeignId('closing_journal_entry_id');
            }
        });
    }
};
