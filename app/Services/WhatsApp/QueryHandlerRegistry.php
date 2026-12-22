<?php

namespace App\Services\WhatsApp;

use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\Handlers\HelpQueryHandler;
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

                return app(WhatsAppPersonaService::class)->genericFailureReply();
            }
        }

        Log::warning("⚠️ [WA-Registry] لم يتم العثور على Handler للنية: {$intent}");

        // سؤال توضيح قصير من الذكاء الاصطناعي (بدون أرقام وبدون مسودة مفتوحة لتجنب التباس نعم/لا مع أوامر المسودة)
        $clarify = $this->sanitizeClarifyQuestion($parsedIntent['clarify_question'] ?? null);
        if ($clarify !== null && empty($parsedIntent['_has_open_draft'])) {
            return "🤔 {$clarify}";
        }

        $examples = [];
        $help     = $this->handlers['help_menu'] ?? null;
        if ($help instanceof HelpQueryHandler) {
            $examples = $help->compactExamples($parsedIntent['user'] ?? null);
        }

        if (!empty($examples)) {
            return app(WhatsAppPersonaService::class)->notUnderstoodReply(
                $examples,
                (string) ($parsedIntent['raw_message'] ?? '')
            );
        }

        return $this->getFallbackResponse();
    }

    /**
     * قبول سؤال التوضيح فقط إذا كان قصيراً وخالياً من الأرقام (حماية من اختلاق مبالغ أو تواريخ).
     */
    protected function sanitizeClarifyQuestion(mixed $question): ?string
    {
        if (!is_string($question)) {
            return null;
        }

        $clean = trim((string) preg_replace('/\s+/u', ' ', $question));
        if ($clean === '' || mb_strlen($clean) > 200) {
            return null;
        }

        if (preg_match('/[0-9\x{0660}-\x{0669}\x{06F0}-\x{06F9}]/u', $clean)) {
            return null;
        }

        return $clean;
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
        return "ما فهمت قصدك تماماً 🤔\n"
            . "جرّب مثلاً: `مبيعات اليوم` · `السيولة` · `سعر وتوفر [صنف]`\n"
            . "أو رسّل *الأوامر* عشان تشوف كل الحاجات المتاحة.";
    }
}