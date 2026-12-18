<?php

namespace App\Console\Commands;

use App\Models\WhatsAppGatewaySession;
use App\Services\WhatsAppGateway\WhatsAppDriverFactory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class CheckWhatsAppGatewayHealthCommand extends Command
{
    protected $signature = 'wa-gateway:health-check';

    protected $description = 'فحص اتصال جلسات البوابة المركزية للواتساب وإرسال تنبيه عند الانقطاع';

    public function handle(WhatsAppDriverFactory $driverFactory): int
    {
        $sessions = WhatsAppGatewaySession::query()->active()->get();

        if ($sessions->isEmpty()) {
            $this->info('لا توجد جلسات واتساب مفعّلة للفحص.');
            return self::SUCCESS;
        }

        foreach ($sessions as $session) {
            $previousStatus = $session->last_status;
            $result         = $driverFactory->forSession($session)->checkConnection($session);
            $connected      = (bool) ($result['connected'] ?? false);
            $status         = (string) ($result['status'] ?? 'unknown');

            $session->forceFill([
                'last_status'     => $status,
                'last_checked_at' => now(),
            ])->save();

            $alertCacheKey = "wa_gw_alert_sent:{$session->id}";

            if ($connected) {
                $this->info("✅ [{$session->name}] متصل ({$status})");

                if ($previousStatus !== null && $previousStatus !== 'connected' && Cache::pull($alertCacheKey)) {
                    $this->sendAlert("✅ تعافى اتصال جلسة الواتساب المركزية [{$session->name}]. الحالة: {$status}");
                }

                continue;
            }

            $this->error("❌ [{$session->name}] غير متصل ({$status})");

            Log::critical('❌ [WA-GW-Health] انقطاع اتصال جلسة الواتساب المركزية', [
                'session' => $session->name,
                'driver'  => $session->driver,
                'status'  => $status,
                'raw'     => $result['raw'] ?? [],
            ]);

            if (Cache::add($alertCacheKey, true, now()->addMinutes(30))) {
                $this->sendAlert(
                    "⚠️ تنبيه: انقطع اتصال جلسة الواتساب المركزية [{$session->name}] ({$session->driver}). الحالة الحالية: {$status}"
                );
            }
        }

        return self::SUCCESS;
    }

    protected function sendAlert(string $message): void
    {
        $telegramToken  = trim((string) config('services.whatsapp_gateway.alert_telegram_bot_token', ''));
        $telegramChatId = trim((string) config('services.whatsapp_gateway.alert_telegram_chat_id', ''));

        if ($telegramToken !== '' && $telegramChatId !== '') {
            try {
                Http::timeout(8)->post("https://api.telegram.org/bot{$telegramToken}/sendMessage", [
                    'chat_id' => $telegramChatId,
                    'text'    => $message,
                ]);
            } catch (Throwable $e) {
                Log::warning('⚠️ [WA-GW-Health] تعذر إرسال تنبيه Telegram: ' . $e->getMessage());
            }
        }

        $alertEmail = trim((string) config('services.whatsapp_gateway.alert_email', ''));
        if ($alertEmail !== '') {
            try {
                Mail::raw($message, function ($mail) use ($alertEmail): void {
                    $mail->to($alertEmail)->subject('تنبيه حالة بوابة الواتساب المركزية');
                });
            } catch (Throwable $e) {
                Log::warning('⚠️ [WA-GW-Health] تعذر إرسال تنبيه البريد الإلكتروني: ' . $e->getMessage());
            }
        }
    }
}
