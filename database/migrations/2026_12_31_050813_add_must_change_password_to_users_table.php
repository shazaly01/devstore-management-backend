<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * علامة تُلزم المستخدم باختيار كلمة مرور جديدة عند أول دخول. القيمة الافتراضية لا تغيّر شيئاً للمستخدمين الحاليين
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'must_change_password')) {
                $table->boolean('must_change_password')
                    ->default(false)
                    ->after('password')
                    ->comment('كلمة المرور الحالية مؤقتة ويجب تغييرها عند أول دخول');
            }
        });
    }

    /**
     * التراجع عن علامة كلمة المرور المؤقتة
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'must_change_password')) {
                $table->dropColumn('must_change_password');
            }
        });
    }
};
