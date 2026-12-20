<?php

namespace App\Services\WhatsApp;

use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

class QueryHandlerRegistry
{
    /**
     * قائمة معالجات الاستعلامات المسجلة في النظام
     *
     * @var array<string, QueryHandlerInterface>
     */
    protected array $handlers = [];

    /**
     * تسجيل معالج استعلام جديد
     */
    public function register(QueryHandlerInterface $handler): void
    {
        $this->handlers[$handler->getIntentName()] =$handler;
    }

    /**
     * تنفيذ الاستعلام المناسب وتسجيل خطوات التنفيذ
     */
    public function handle(array $parsedIntent): string
    {
        $intent =$parsedIntent['intent'] ?? 'unknown';

        Log::info(" [WA-Registry] استلام نية لمعالجتها", [
            'intent'  => $intent,
            'payload' => $parsedIntent,
        ]);

        if (isset($this->handlers[$intent])) {
            try {
                Log::info(" [WA-Registry] توجيه النية للـ Handler المسجل: " . get_class($this->handlers[$intent]));

                $response =$this->handlers[$intent]->handle($parsedIntent);

                Log::info(" [WA-Registry] تم توليد الرد بنجاح", [
                    'intent'   => $intent,
                    'response' => $response,
                ]);

                return $response;

            } catch (Throwable $e) {
                Log::error("❌ [WA-Registry] خطأ أثناء تنفيذ الـ Handler [{$intent}]", [
                    'error'   => $e->getMessage(),
                    'trace'   => $e->getTraceAsString(),
                    'payload' => $parsedIntent,
                ]);

                return "⚠️ تعذر استكمال الاستعلام حالياً بسبب خطأ غير متوقع. يرجى المحاولة لاحقاً.";
            }
        }

        Log::warning("⚠️ [WA-Registry] لم يتم العثور على Handler للنية: {$intent}");

        if (isset($this->handlers['help_menu'])) {
            return "عذراً، لم أفهم طلبك بدقة.\n\n"
                . $this->handlers['help_menu']->handle($parsedIntent);
        }

        return $this->getFallbackResponse();
    }

    /**
     * جلب جميع المعالجات المسجلة
     */
    public function getRegisteredHandlers(): array
    {
        return $this->handlers;
    }

    /**
     * الرد التوضيحي الافتراضي المناسب لشاشة الهاتف عند عدم تسجيل help_menu
     */
    protected function getFallbackResponse(): string
    {
        return "عذراً، لم أفهم طلبك بدقة.\n\n"
            . "أهم الأوامر السريعة:\n"
            . "• `مبيعات اليوم` أو `مبيعات هذا الشهر`\n"
            . "• `السيولة` أو `مصروفات اليوم`\n"
            . "• `سعر وتوفر [اسم الصنف]`\n"
            . "• `رصيد [اسم العميل أو المورد]`\n"
            . "• `النواقص` أو `ديون العملاء`\n\n"
            . "اكتب سؤالك مباشرة وسأرد عليك فوراً.";
    }
}