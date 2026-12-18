<?php

namespace App\Jobs;

use App\Models\WhatsAppGatewaySession;
use App\Services\WhatsAppGateway\WhatsAppDriverFactory;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendGatewayWhatsAppMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * يُسمح بإعادة الجدولة عند انتظار قفل الإرسال المتسلسل حتى انتهاء retryUntil.
     */
    public int $tries = 0;

    /**
     * إيقاف المهمة فوراً في حال حدوث استثناءات حقيقية متكررة لمنع التكرار.
     */
    public int $maxExceptions = 2;

    public int $timeout = 35;

    public function __construct(
        public int $sessionId,
        public string $recipient,
        public string $message,
        public bool $simulateTyping = true,
    ) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(3);
    }

    /**
     * تسلسل الإرسال لكل جلسة لمنع خروج عدة رسائل في نفس الثانية وتقليل خطر الحظر.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping("wa_outbound_{$this->sessionId}"))
                ->releaseAfter(2)
                ->expireAfter(45),
        ];
    }

    public function handle(WhatsAppDriverFactory $driverFactory): void
    {
        $session = WhatsAppGatewaySession::query()->active()->find($this->sessionId);

        if ($session === null) {
            Log::warning('⚠️ [WA-GW] تعذر الإرسال: الجلسة غير موجودة أو موقفة', [
                'session_id' => $this->sessionId,
                'recipient'  => $this->recipient,
            ]);
            return;
        }

        $driver = $driverFactory->forSession($session);
        $driver->sendMessage($session, $this->recipient, $this->message, $this->simulateTyping);
    }
}
