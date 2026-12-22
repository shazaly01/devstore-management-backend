<?php

namespace App\Jobs;

use App\Models\WhatsAppGatewaySession;
use App\Services\WhatsAppGateway\WhatsAppDriverFactory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * إظهار مؤشر "يكتب..." للمرسل فور وصول رسالته إلى البوابة، في مهمة مستقلة
 * حتى لا يتأخر توجيه الرسالة لخادم العميل ولا يدخل في طابور الإرسال المتسلسل.
 */
class SendGatewayTypingIndicatorJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 10;

    public function __construct(
        public int $sessionId,
        public string $recipient,
    ) {}

    public function handle(WhatsAppDriverFactory $driverFactory): void
    {
        $session = WhatsAppGatewaySession::query()->active()->find($this->sessionId);

        if ($session === null || trim($this->recipient) === '') {
            return;
        }

        $driverFactory->forSession($session)->startTyping($session, $this->recipient);
    }
}
