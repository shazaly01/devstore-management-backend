<?php

namespace App\Jobs;

use App\Models\WhatsAppGatewayTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ForwardWhatsAppMessageToTenantJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * محاولة واحدة فقط لمنع تكرار معالجة الرسالة واستنزاف رصيد الذكاء الاصطناعي لدى العميل.
     */
    public int $tries = 1;

    public int $timeout = 20;

    public function __construct(
        public int $tenantId,
        public int $sessionId,
        public string $sessionName,
        public string $senderPhone,
        public string $replyTo,
        public string $messageText,
        public string $messageId,
    ) {}

    public function handle(): void
    {
        $tenant = WhatsAppGatewayTenant::query()->active()->find($this->tenantId);

        if ($tenant === null) {
            Log::warning('⚠️ [WA-GW] تعذر التوجيه: الشركة غير موجودة أو موقفة', [
                'tenant_id'  => $this->tenantId,
                'message_id' => $this->messageId,
            ]);
            return;
        }

        try {
            $response = Http::withHeaders([
                'X-Tenant-Code'    => $tenant->code,
                'X-Gateway-Secret' => $tenant->webhook_secret,
            ])
                ->acceptJson()
                ->timeout(10)
                ->post($tenant->webhook_url, [
                    'event'        => 'message',
                    'message_id'   => $this->messageId,
                    'sender_phone' => $this->senderPhone,
                    'reply_to'     => $this->replyTo,
                    'message'      => $this->messageText,
                    'session'      => $this->sessionName,
                ]);

            if ($response->successful()) {
                return;
            }

            Log::error('❌ [WA-GW] فشل توجيه الرسالة لخادم العميل', [
                'tenant_code' => $tenant->code,
                'webhook_url' => $tenant->webhook_url,
                'status'      => $response->status(),
                'body'        => mb_substr($response->body(), 0, 500),
                'message_id'  => $this->messageId,
            ]);
        } catch (Throwable $e) {
            Log::error('❌ [WA-GW] استثناء أثناء توجيه الرسالة لخادم العميل', [
                'tenant_code' => $tenant->code,
                'webhook_url' => $tenant->webhook_url,
                'message_id'  => $this->messageId,
                'error'       => $e->getMessage(),
            ]);
        }

        SendGatewayWhatsAppMessageJob::dispatch(
            $this->sessionId,
            $this->replyTo !== '' ? $this->replyTo : $this->senderPhone,
            "⚠️ عذراً، خادم نظام ({$tenant->name}) غير متاح حالياً. يرجى المحاولة بعد قليل.",
            false
        );
    }
}
