<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class ResetUserPasswordCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'user:reset-password {username : اسم المستخدم المراد إعادة تعيين كلمة مروره}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'إعادة تعيين كلمة مرور مستخدم (مثل المدير العام عند النسيان) إلى كلمة مؤقتة تُغيَّر عند أول دخول';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $username = (string) $this->argument('username');

        // حساب النظام الآلي ليس لاستخدام البشر فلا تُصدر له كلمة مرور
        if ($username === 'system_core') {
            $this->error('لا يمكن إعادة تعيين كلمة مرور حساب النظام الآلي.');

            return self::FAILURE;
        }

        $user = User::where('username', $username)->first();

        if (!$user) {
            $this->error("لا يوجد مستخدم باسم: {$username}");

            return self::FAILURE;
        }

        if (!$this->confirm("إعادة تعيين كلمة مرور ({$user->full_name}) وإنهاء جلساته المفتوحة؟")) {
            return self::SUCCESS;
        }

        $temporaryPassword = $user->resetToTemporaryPassword();

        $this->info("كلمة المرور المؤقتة: {$temporaryPassword}");
        $this->line('سيُطلب من المستخدم اختيار كلمة جديدة عند أول دخول.');

        return self::SUCCESS;
    }
}
