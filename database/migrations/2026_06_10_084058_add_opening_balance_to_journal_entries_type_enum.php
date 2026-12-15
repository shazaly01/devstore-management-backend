<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            // استخدام الاستعلام المباشر (Raw SQL) لتعديل عمود الـ ENUM وإضافة النوع الجديد بأمان وموثوقية عالية في محرك MySQL
            DB::statement("ALTER TABLE `journal_entries` MODIFY COLUMN `type` ENUM('journal', 'receipt', 'payment', 'opening_balance') NOT NULL DEFAULT 'journal'");
            return;
        }

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->enum('type', ['journal', 'receipt', 'payment', 'opening_balance'])->default('journal')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            // إعادة الحقل إلى حالته الأصلية عند التراجع (تأكد محاسبياً من عدم وجود قيود 'opening_balance' قبل التراجع)
            DB::statement("ALTER TABLE `journal_entries` MODIFY COLUMN `type` ENUM('journal', 'receipt', 'payment') NOT NULL DEFAULT 'journal'");
            return;
        }

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->enum('type', ['journal', 'receipt', 'payment'])->default('journal')->change();
        });
    }
};
