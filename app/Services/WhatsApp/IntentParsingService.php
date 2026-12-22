<?php

namespace App\Services\WhatsApp;

use App\Services\WhatsApp\AI\DeepSeekAiProvider;
use App\Services\WhatsApp\AI\GeminiAiProvider;
use Illuminate\Support\Facades\Log;

class IntentParsingService
{
    public const MODE_DEEPSEEK = 'deepseek';
    public const MODE_HYBRID   = 'hybrid';
    public const MODE_GEMINI   = 'gemini';

    /**
     * الحد الأقصى لطول الرسالة النصية المرسلة للتحليل (يسمح بالطلبيات المكتوبة الطويلة).
     */
    public const MAX_TEXT_CHARS = 4000;

    protected DeepSeekAiProvider $deepSeekProvider;
    protected GeminiAiProvider $geminiProvider;
    protected DocumentTextExtractorService $documentExtractor;

    public function __construct(
        ?DeepSeekAiProvider $deepSeekProvider = null,
        ?GeminiAiProvider $geminiProvider = null,
        ?DocumentTextExtractorService $documentExtractor = null
    ) {
        $this->deepSeekProvider  = $deepSeekProvider ?? app(DeepSeekAiProvider::class);
        $this->geminiProvider    = $geminiProvider ?? app(GeminiAiProvider::class);
        $this->documentExtractor = $documentExtractor ?? app(DocumentTextExtractorService::class);
    }

    /**
     * المسار السريع للأنماط المباشرة الشائعة بألفاظ السوق المباشرة (0 توكن)
     */
    protected array $quickPatterns = [
        // 1. دليل الأوامر والمساعدة
        '/^(التعليمات|تعليمات|مساعدة|الاوامر|الأوامر|القائمة|منيو|دليل|اوامر|أوامر|help|menu|\?|؟)$/ui' => ['intent' => 'help_menu'],

        // 2. المبيعات
        '/^(مبيعات اليوم|دخل اليوم|مبيعات لليوم)$/u'           => ['intent' => 'sales_report', 'period' => 'today'],
        '/^(مبيعات امس|مبيعات أمس|دخل امس)$/u'               => ['intent' => 'sales_report', 'period' => 'yesterday'],
        '/^(مبيعات هذا الاسبوع|مبيعات الاسبوع)$/u'           => ['intent' => 'sales_report', 'period' => 'this_week'],
        '/^(مبيعات الاسبوع الماضي|مبيعات الاسبوع الفات)$/u'  => ['intent' => 'sales_report', 'period' => 'last_week'],
        '/^(مبيعات هذا الشهر|مبيعات الشهر)$/u'               => ['intent' => 'sales_report', 'period' => 'this_month'],
        '/^(مبيعات الشهر الماضي|مبيعات الشهر الفات)$/u'      => ['intent' => 'sales_report', 'period' => 'last_month'],

        // 3. السيولة والخزائن والبنوك
        '/^(السيولة|موقف السيولة|الكاش|رصيد الخزائن|رصيد الخزينة|البنوك|رصيد البنك)$/u' => ['intent' => 'liquidity_summary'],

        // 4. المصروفات
        '/^(مصروفات اليوم|صرفيات اليوم)$/u'                   => ['intent' => 'expenses_summary', 'period' => 'today'],
        '/^(مصروفات امس|مصروفات أمس|صرفيات امس)$/u'           => ['intent' => 'expenses_summary', 'period' => 'yesterday'],
        '/^(مصروفات هذا الاسبوع|صرفيات هذا الاسبوع)$/u'       => ['intent' => 'expenses_summary', 'period' => 'this_week'],
        '/^(مصروفات هذا الشهر|صرفيات هذا الشهر)$/u'           => ['intent' => 'expenses_summary', 'period' => 'this_month'],
        '/^(مصروفات الشهر الماضي|صرفيات الشهر الفات)$/u'      => ['intent' => 'expenses_summary', 'period' => 'last_month'],

        // 5. المخزون والنواقص
        '/^(النواقص|تقرير النواقص|الاصناف المنتهية)$/u'        => ['intent' => 'low_stock'],

        // 6. ديون وأرصدة العملاء
        '/^(ديون العملاء|ارصدة العملاء|أرصدة العملاء|حسابات العملاء|كبار العملاء|كبار المدينين)$/u' => ['intent' => 'top_debtors'],

        // 7. مستحقات وديون الموردين
        '/^(مستحقات الموردين|ديون الموردين|ارصدة الموردين|أرصدة الموردين|حسابات الموردين|كبار الموردين)$/u' => ['intent' => 'top_creditors'],

        // 8. التشغيلات (الباتشات) وتنبيهات الصلاحية
        '/^(تقرير الصلاحيات|الصلاحيات|تنبيهات الصلاحية|رادار الصلاحيات|تقرير الباتشات|تقرير التشغيلات)$/u' => ['intent' => 'batch_report', 'batch_filter' => 'all'],
        '/^(الباتشات المنتهية|التشغيلات المنتهية|منتهي الصلاحية|الاصناف المنتهية الصلاحية|الأصناف المنتهية الصلاحية|المنتهي الصلاحية)$/u' => ['intent' => 'batch_report', 'batch_filter' => 'expired'],
        '/^(القريبة من الانتهاء|الأصناف القريبة من الانتهاء|الاصناف القريبة من الانتهاء|الباتشات القريبة من الانتهاء|قريب الانتهاء|صلاحيات قريبة)$/u' => ['intent' => 'batch_report', 'batch_filter' => 'expiring_soon'],

        // 9. تقارير واستعلامات المناديب (الخدمة الذاتية وتقارير الإدارة)
        '/^(صيدلياتي|عملائي|مديونيات صيدلياتي|ديون صيدلياتي|مديونيات عملائي|ديون عملائي|حسابات صيدلياتي|صيدلياتى|عملائى)$/u' => ['intent' => 'rep_customers'],
        '/^(صيدليات المناديب|مديونيات المناديب)$/u' => ['intent' => 'rep_customers'],
        '/^(نسبتي|نسبتى|عمولاتي|عمولاتى|مستحقاتي|مستحقاتى|نسبتي ومستحقاتي|نسبتى ومستحقاتى|عمولاتي ومستحقاتي|عمولاتي هذا الشهر|مستحقاتي هذا الشهر)$/u' => ['intent' => 'rep_statement', 'rep_section' => 'commissions', 'period' => 'this_month'],
        '/^(عمولاتي الشهر الماضي|مستحقاتي الشهر الماضي|عمولاتي الشهر الفات|مستحقاتي الشهر الفات)$/u' => ['intent' => 'rep_statement', 'rep_section' => 'commissions', 'period' => 'last_month'],
        '/^(عمولاتي هذا الاسبوع|عمولاتي هذا الأسبوع|مستحقاتي هذا الاسبوع|مستحقاتي هذا الأسبوع)$/u' => ['intent' => 'rep_statement', 'rep_section' => 'commissions', 'period' => 'this_week'],
        '/^(عمولاتي اليوم|مستحقاتي اليوم|مبيعاتي اليوم)$/u' => ['intent' => 'rep_statement', 'rep_section' => 'commissions', 'period' => 'today'],
        '/^(كشف حسابي|كشف حسابى|حركاتي|حركاتى|كشف حسابي هذا الشهر|كشف حسابى هذا الشهر)$/u' => ['intent' => 'rep_statement', 'rep_section' => 'statement', 'period' => 'this_month'],
        '/^(كشف حسابي الشهر الماضي|كشف حسابى الشهر الماضي|كشف حسابي الشهر الفات)$/u' => ['intent' => 'rep_statement', 'rep_section' => 'statement', 'period' => 'last_month'],
        '/^(كشف حسابي الشامل|كشف حسابى الشامل|كل حركاتي)$/u' => ['intent' => 'rep_statement', 'rep_section' => 'statement', 'period' => 'all'],
        '/^(تقرير المناديب|أداء المناديب|اداء المناديب|مستحقات المناديب|عمولات المناديب|تقرير المناديب هذا الشهر)$/u' => ['intent' => 'rep_statement', 'rep_section' => 'commissions', 'period' => 'this_month'],
        '/^(تقرير المناديب الشهر الماضي|أداء المناديب الشهر الماضي|اداء المناديب الشهر الماضي)$/u' => ['intent' => 'rep_statement', 'rep_section' => 'commissions', 'period' => 'last_month'],
    ];

    /**
     * تحليل نية النص أو الوسائط الواردة من الواتساب وفق وضع الذكاء الاصطناعي المضبوط (deepseek | hybrid | gemini).
     *
     * @param  array{path?: string, mime_type: string, category: string, filename?: string, contents?: string}|null  $media
     * @param  array<string, mixed>|null  $activeSession
     */
    public function parseIntent(
        string $userMessage,
        string $phoneNumber,
        ?array $media = null,
        ?array $activeSession = null
    ): ?array {
        if ($media !== null) {
            return $this->parseMediaIntent($userMessage, $media, $activeSession);
        }

        $cleanedMessage = $this->sanitizeInput($userMessage, self::MAX_TEXT_CHARS);
        $wasTruncated   = mb_strlen($this->sanitizeInput($userMessage, PHP_INT_MAX)) > self::MAX_TEXT_CHARS;

        if (empty($cleanedMessage)) {
            return null;
        }

        // 1. فحص المسار السريع للأوامر المباشرة (0 توكن واستجابة فورية)
        $quickResult = $this->matchQuickPattern($cleanedMessage);
        if ($quickResult !== null) {
            return $quickResult;
        }

        // 1.4 المسار السريع لتقارير مراكز التكلفة / الفروع (0 توكن)
        if (preg_match('/^مبيعات\s+(?:(اليوم|امس|أمس|هذا\s+الاسبوع|هذا\s+الأسبوع|الاسبوع|الأسبوع|الاسبوع\s+الماضي|الأسبوع\s+الماضي|هذا\s+الشهر|الشهر|الشهر\s+الماضي)\s+)?(?:فرع|مركز(?:\s+تكلف[ةه])?)\s+(.+)$/u', $cleanedMessage, $matches)) {
            return [
                'intent'      => 'sales_report',
                'cost_center' => trim($matches[2]),
                'period'      => $this->mapQuickPeriod($matches[1] ?? ''),
                'date'        => null,
                'item_name'   => null,
                'party_name'  => null,
                'party_type'  => 'all',
            ];
        }

        if (preg_match('/^(?:مصروفات|صرفيات)\s+(?:(اليوم|امس|أمس|هذا\s+الاسبوع|هذا\s+الأسبوع|الاسبوع|الأسبوع|الاسبوع\s+الماضي|الأسبوع\s+الماضي|هذا\s+الشهر|الشهر|الشهر\s+الماضي)\s+)?(?:فرع|مركز(?:\s+تكلف[ةه])?)\s+(.+)$/u', $cleanedMessage, $matches)) {
            return [
                'intent'      => 'expenses_summary',
                'cost_center' => trim($matches[2]),
                'period'      => $this->mapQuickPeriod($matches[1] ?? ''),
                'date'        => null,
                'item_name'   => null,
                'party_name'  => null,
                'party_type'  => 'all',
            ];
        }

        if (preg_match('/^(?:النواقص|نواقص|تقرير\s+النواقص)\s+(?:فرع|مركز(?:\s+تكلف[ةه])?)\s+(.+)$/u', $cleanedMessage, $matches)) {
            return [
                'intent'      => 'low_stock',
                'cost_center' => trim($matches[1]),
                'period'      => null,
                'date'        => null,
                'item_name'   => null,
                'party_name'  => null,
                'party_type'  => 'all',
            ];
        }

        // 1.5 المسار السريع لاستعلام سعر وتوفر صنف (0 توكن)
        if (preg_match('/^(?:سعر\s+وتوفر|توفر\s+وسعر|استعلام\s+صنف)\s+(.+)$/u', $cleanedMessage, $matches)) {
            return [
                'intent'     => 'rep_item_inquiry',
                'period'     => null,
                'date'       => null,
                'item_name'  => trim($matches[1]),
                'party_name' => null,
                'party_type' => 'all',
            ];
        }

        // 1.6 المسار السريع لتقارير الباتشات والصلاحيات (0 توكن)
        if (preg_match('/^(?:باتشات|تشغيلات|تقرير\s+باتشات|تقرير\s+تشغيلات)\s+(.+)$/u', $cleanedMessage, $matches)) {
            return [
                'intent'       => 'batch_report',
                'item_name'    => trim($matches[1]),
                'batch_number' => null,
                'batch_filter' => 'all',
                'warning_days' => null,
            ];
        }

        if (preg_match('/^(?:باتش|تشغيلة|تشغيله|رقم\s+باتش|رقم\s+تشغيلة)\s+(.+)$/u', $cleanedMessage, $matches)) {
            return [
                'intent'       => 'batch_report',
                'item_name'    => null,
                'batch_number' => trim($matches[1]),
                'batch_filter' => 'all',
                'warning_days' => null,
            ];
        }

        if (preg_match('/^(?:تقرير\s+)?(?:الصلاحيات|صلاحيات|الباتشات\s+القريبة)\s+خلال\s+(\d{1,3})\s*(?:يوم|أيام|ايام)?$/u', $cleanedMessage, $matches)) {
            return [
                'intent'       => 'batch_report',
                'item_name'    => null,
                'batch_number' => null,
                'batch_filter' => 'expiring_soon',
                'warning_days' => (int) $matches[1],
            ];
        }

        // 1.7 المسار السريع لاستعلامات الإدارة عن مندوب محدد (0 توكن)
        if (preg_match('/^(?:صيدليات|مديونيات|عملاء)\s+المندوب\s+(.+)$/u', $cleanedMessage, $matches)) {
            return [
                'intent'   => 'rep_customers',
                'rep_name' => trim($matches[1]),
            ];
        }

        if (preg_match('/^كشف\s+حساب\s+المندوب\s+(.+)$/u', $cleanedMessage, $matches)) {
            return [
                'intent'      => 'rep_statement',
                'rep_name'    => trim($matches[1]),
                'rep_section' => 'statement',
                'period'      => 'this_month',
            ];
        }

        if (preg_match('/^(?:مستحقات|عمولات|نسبة|نسب)\s+المندوب\s+(.+)$/u', $cleanedMessage, $matches)) {
            return [
                'intent'      => 'rep_statement',
                'rep_name'    => trim($matches[1]),
                'rep_section' => 'commissions',
                'period'      => 'this_month',
            ];
        }

        // 2. التحيات والمجاملات ترد برد ودّي قصير بدل قائمة الأوامر (0 توكن)
        $smallTalk = app(WhatsAppPersonaService::class)->detectSmallTalk($cleanedMessage);
        if ($smallTalk !== null) {
            return [
                'intent'          => 'small_talk',
                'small_talk_kind' => $smallTalk,
            ];
        }

        // 3. الاستعانة بمزود الذكاء الاصطناعي حسب الوضع المضبوط (حد توكن أعلى للطلبيات النصية الطويلة لمنع قطع الـ JSON)
        $maxTokens = mb_strlen($cleanedMessage) > 600 ? 4096 : 900;
        $parsed    = $this->executeAiInference($cleanedMessage, null, $maxTokens, $activeSession, $phoneNumber);

        if ($parsed !== null && $wasTruncated) {
            $parsed['_input_truncated'] = true;
        }

        return $parsed;
    }

    /**
     * معالجة الوسائط (DOCX / XLSX / CSV محلياً لجميع الأوضاع، و الصوت / الصور / PDF عبر Gemini في وضعي hybrid و gemini).
     *
     * @param  array{path?: string, mime_type: string, category: string, filename?: string, contents?: string}  $media
     * @param  array<string, mixed>|null  $activeSession
     */
    protected function parseMediaIntent(string $caption, array $media, ?array $activeSession = null): ?array
    {
        $mimeType = (string) ($media['mime_type'] ?? '');
        $filename = (string) ($media['filename'] ?? '');
        $category = (string) ($media['category'] ?? 'document');

        // 1. المستندات المكتبية (DOCX / XLSX / XLS / CSV / TXT) تُستخرج محلياً وتعمل على جميع الأوضاع الثلاثة
        if ($this->documentExtractor->canExtractLocally($mimeType, $filename)) {
            $path = (string) ($media['path'] ?? '');
            $extracted = $path !== ''
                ? $this->documentExtractor->extract($path, $mimeType, $filename)
                : null;

            if ($extracted === null) {
                return [
                    'intent'   => 'unsupported_media',
                    '_message' => '⚠️ تعذر قراءة محتوى الملف المرسل. يرجى التأكد أن الملف غير تالف أو محمي بكلمة مرور.',
                ];
            }

            $cleanCaption = $this->sanitizeInput($caption, 500);
            $combinedText = $cleanCaption !== ''
                ? "ملاحظة المرسل: {$cleanCaption}\n\nمحتوى الملف ({$filename}):\n{$extracted}"
                : "محتوى الملف ({$filename}):\n{$extracted}";

            $parsed = $this->executeAiInference(
                $this->sanitizeInput($combinedText, DocumentTextExtractorService::MAX_CHARS + 600),
                null,
                2500,
                $activeSession
            );

            if ($parsed !== null) {
                $parsed['_input_source']          = 'document';
                $parsed['_requires_confirmation'] = true;
            }

            return $parsed;
        }

        // 2. الصوت والصور وملفات PDF تتطلب وضع hybrid أو gemini ومفتاح Gemini مهيأ
        $mode = $this->getActiveMode();
        if ($mode === self::MODE_DEEPSEEK) {
            return [
                'intent'   => 'unsupported_media',
                '_message' => "ℹ️ معالجة الرسائل الصوتية والصور وملفات PDF غير مفعّلة في الباقة الحالية.\nيمكنك إرسال طلبك نصياً أو كملف Word (.docx) أو Excel (.xlsx).",
            ];
        }

        if (!$this->geminiProvider->isConfigured()) {
            Log::warning('⚠️ [WA-IntentParsing] وضع الوسائط مفعّل ولكن GEMINI_API_KEY غير مضبوط.');

            return [
                'intent'   => 'unsupported_media',
                '_message' => '⚠️ خدمة معالجة الصوت والصور وملفات PDF غير مهيأة حالياً. يرجى مراجعة الإدارة.',
            ];
        }

        $cleanCaption = $this->sanitizeInput($caption, 500);
        $mediaPrompt  = $cleanCaption !== ''
            ? "تعليق المرسل مع المرفق: {$cleanCaption}"
            : match ($category) {
                'audio' => 'استمع للرسالة الصوتية واستخرج النية أو تفاصيل مسودة الفاتورة كاملة، وضع نص ما قيل في حقل transcript.',
                'image' => 'اقرأ الصورة (فاتورة أو طلبية) واستخرج النية وكل الأصناف والكميات والعميل إن وجدت.',
                default => 'اقرأ ملف PDF المرفق واستخرج النية وكل الأصناف والكميات والعميل إن وجدت.',
            };

        $parsed = $this->executeAiInference($mediaPrompt, $media, 2500, $activeSession);
        if ($parsed !== null) {
            $parsed['_input_source']          = $category;
            $parsed['_requires_confirmation'] = true;
        }

        return $parsed;
    }

    /**
     * الوضع الفعّال لتحليل الذكاء الاصطناعي (deepseek | hybrid | gemini).
     */
    public function getActiveMode(): string
    {
        $mode = strtolower(trim((string) config('services.whatsapp_ai.mode', self::MODE_DEEPSEEK)));

        return in_array($mode, [self::MODE_DEEPSEEK, self::MODE_HYBRID, self::MODE_GEMINI], true)
            ? $mode
            : self::MODE_DEEPSEEK;
    }

    /**
     * تحويل لفظ الفترة الزمنية في المسار السريع إلى رمز الفترة الموحد.
     */
    protected function mapQuickPeriod(string $label): string
    {
        $normalized = trim(str_replace(['أ', 'إ', 'آ'], 'ا', $label));

        return match (true) {
            $normalized === '' || $normalized === 'اليوم' => 'today',
            $normalized === 'امس' => 'yesterday',
            str_contains($normalized, 'الاسبوع الماضي') || str_contains($normalized, 'الاسبوع الفات') => 'last_week',
            str_contains($normalized, 'الاسبوع') => 'this_week',
            str_contains($normalized, 'الشهر الماضي') || str_contains($normalized, 'الشهر الفات') => 'last_month',
            str_contains($normalized, 'الشهر') => 'this_month',
            default => 'today',
        };
    }

    /**
     * مطابقة النص بالمسار السريع
     */
    protected function matchQuickPattern(string $text): ?array
    {
        foreach ($this->quickPatterns as $pattern => $result) {
            if (preg_match($pattern, $text)) {
                return array_merge([
                    'cost_center' => null,
                    'period'      => null,
                    'date'        => null,
                    'item_name'   => null,
                    'party_name'  => null,
                    'party_type'  => 'all',
                ], $result);
            }
        }

        return null;
    }

    /**
     * توجيه التحليل لمزود الذكاء الاصطناعي حسب الوضع (deepseek | hybrid | gemini) مع Auto-Fallback اختياري في الوضع الهجين.
     *
     * @param  array{path?: string, mime_type: string, category: string, filename?: string, contents?: string}|null  $media
     * @param  array<string, mixed>|null  $activeSession
     */
    protected function executeAiInference(
        string $message,
        ?array $media = null,
        int $maxTokens = 900,
        ?array $activeSession = null,
        ?string $phoneNumber = null
    ): ?array {
        $today       = now()->format('Y-m-d');
        $dayName     = now()->locale('ar')->isoFormat('dddd');
        $contextLine = $activeSession !== null
            ? "\n" . app(WhatsAppDraftSessionService::class)->buildContextLine($activeSession)
            : '';

        // سياق آخر استعلام قرائي (للأسئلة المتابِعة) فقط للنصوص وعند عدم وجود مسودة مفتوحة
        if ($phoneNumber !== null && $phoneNumber !== '' && $media === null && $activeSession === null) {
            $memory   = app(WhatsAppConversationMemoryService::class);
            $snapshot = $memory->get($phoneNumber);
            if ($snapshot !== null) {
                $contextLine .= "\n" . $memory->buildContextLine($snapshot);
            }
        }
        $userPayload = "[تاريخ اليوم: {$today} ({$dayName})]{$contextLine}\nاستعلام: {$message}";
        $system      = $this->getStaticSystemPrompt();

        if ($media !== null) {
            return $this->geminiProvider->parse($system, $userPayload, $media, $maxTokens);
        }

        $mode = $this->getActiveMode();

        if ($mode === self::MODE_GEMINI) {
            return $this->geminiProvider->parse($system, $userPayload, null, $maxTokens);
        }

        if ($mode === self::MODE_HYBRID) {
            $result = $this->deepSeekProvider->isConfigured()
                ? $this->deepSeekProvider->parse($system, $userPayload, null, $maxTokens)
                : null;

            if ($result !== null) {
                return $result;
            }

            $fallbackEnabled = (bool) config('services.whatsapp_ai.fallback', true);
            if ($fallbackEnabled && $this->geminiProvider->isConfigured()) {
                Log::info('ℹ️ [WA-IntentParsing] تم تفعيل التحويل التلقائي (Auto-Fallback) إلى Gemini.');

                return $this->geminiProvider->parse($system, $userPayload, null, $maxTokens);
            }

            return null;
        }

        return $this->deepSeekProvider->parse($system, $userPayload, null, $maxTokens);
    }

    /**
     * موجه نظام ثابت ومكثف 100% لتحقيق أقصى نسبة Cache Hit وتوفير التوكن
     */
    protected function getStaticSystemPrompt(): string
    {
        return <<<PROMPT
Parse ERP queries (text, audio transcript, image, PDF, or document table) into JSON only:
{
  "intent": "sales_report|liquidity_summary|expenses_summary|top_creditors|top_debtors|party_balance|item_stock|rep_item_inquiry|batch_report|low_stock|latest_invoice|rep_customers|rep_statement|create_sale_draft|create_purchase_draft|create_draft_ambiguous|create_item_draft|draft_session_confirm|draft_session_cancel|draft_session_edit|draft_session_remove|draft_session_update|help_menu|small_talk|unknown",
  "cost_center": "clean branch/cost center name or code|null",
  "period": "today|yesterday|this_week|last_week|this_month|last_month|all|null",
  "date": "YYYY-MM-DD|null",
  "item_name": "clean string|null",
  "batch_number": "clean batch/lot code|null",
  "batch_filter": "all|expired|expiring_soon|available|null",
  "warning_days": null,
  "rep_name": "clean sales representative name or code|null",
  "rep_section": "commissions|statement|null",
  "party_name": "clean string|null",
  "party_type": "customer|supplier|all",
  "customer_name": "clean string|null",
  "supplier_name": "clean string|null",
  "currency_code": "USD|EUR|SAR|AED|EGP|SDG|null",
  "category_name": "clean string|null",
  "barcode": "digits string|null",
  "unit_name": "clean string|null",
  "cost": null,
  "selling_price": null,
  "expiry_date": "YYYY-MM-DD|null",
  "item_type": "product|service|raw_material|null",
  "payment_type": "cash|card|credit|null",
  "transcript": "short Arabic summary of spoken audio or null",
  "target_item": "item name/number to remove or update when editing an open session, or null",
  "target_qty": null,
  "edits": [{"action": "remove|replace|update_qty", "target": "line number from DRAFT_ITEMS (digits) or item name", "new_name": "replacement item name|null", "new_alt_name": "null|opposite-script name", "new_qty": null, "new_unit": "unit name|null"}],
  "clarify_question": "one short clarifying question in light Sudanese Arabic|null",
  "items": [{"name": "clean item name", "alt_name": "transliterated name in opposite script (Arabic<->English) or null", "qty": 1, "unit": "unit name|null", "unit_cost": null, "batch_number": null, "expiry_date": "YYYY-MM-DD|null"}]
}

Cost center / branch:
- If user mentions a branch or cost center (e.g. "فرع ...", "مركز تكلفة ...", "مركز ..."), put only its clean name or code in "cost_center"; otherwise null.

Rules:
1. Strip query words (رصيد, سعر, حساب, كم, كشف, توفر) from item_name/party_name.
2. In sales/expenses: set period (today, yesterday, this_week, last_week, this_month, last_month). If relative periodic, date=null.
3. If explicit date given, parse to YYYY-MM-DD.
4. "ديون العملاء", "ارصدة العملاء", "كبار العملاء" -> intent: "top_debtors".
5. "مستحقات الموردين", "ديون الموردين", "ارصدة الموردين" -> intent: "top_creditors".
6. Sales draft (e.g. "فاتورة مبيعات لـ...", "بيع لـ...", "طلبية عميل..."): return intent="create_sale_draft", set customer_name, payment_type, and ALL rows in items.
7. Purchase draft (e.g. "فاتورة مشتريات من...", "شراء من...", "فاتورة مورد...", "توريد من..."): return intent="create_purchase_draft", set supplier_name, currency_code if foreign currency shown, payment_type, and ALL rows in items (include unit_cost, batch_number, expiry_date YYYY-MM-DD if shown).
8. If user sends an invoice/order/table/image/PDF/voice with items where it is NOT clear whether it is a sale or a purchase (no explicit sale/purchase/customer/supplier wording), return intent="create_draft_ambiguous", set party_name if visible, and extract ALL rows into items.
9. When user asks for selling price, availability, or expiry of an item (e.g. "سعر وتوفر ...", "سعر ...", "صلاحية ..."), return intent="rep_item_inquiry" and set item_name.
10. If input is audio, put a faithful Arabic transcript in "transcript".
11. For medicine, cosmetic, or electronics items, set "alt_name" to the common spelling in the opposite language (Arabic <-> English) when helpful (e.g. "أوجمنتين 1 جم" -> alt_name "Augmentin 1g", "Nivea 400ml" -> alt_name "نيفيا 400 مل"). For English acronyms spoken/written in Arabic letters (e.g. "بي ان سي كاميرات", "يو اس بي", "اتش دي ام اي", "دي في ار"), keep the acronym in "name" (e.g. "BNC كاميرات") and put the Arabic letter-spelled form in "alt_name" (e.g. "بي ان سي كاميرات"), or vice versa.
12. When user wants to ADD a NEW item/product to the catalog (e.g. "صنف جديد", "أضف صنف", "سجل منتج") OR sends a clear photo of a single product box/packaging/label (not an invoice table): return intent="create_item_draft", set item_name (full brand + strength/volume from label/caption), barcode (digits if visible), category_name, unit_name, cost, selling_price, expiry_date (YYYY-MM-DD if visible), and item_type ("product" default).
13. When [OPEN_DRAFT_SESSION] is present in user input:
    - If user says to confirm/save/finish the open draft (e.g. "خلاص اعتمدها", "احفظ المسودة", "تم"), return intent="draft_session_confirm".
    - If user says to cancel/discard it (e.g. "الغي الفاتورة"), return intent="draft_session_cancel".
    - If user corrects the draft (remove, replace/substitute, or change qty of items; possibly several corrections in one message, e.g. "شيل السيتال، والتالت غلط قصدي فولتارين 75، وخلي الأوجمنتين 8"), return intent="draft_session_edit" with one entry per correction in "edits" in spoken order: action="remove" (target), action="replace" (target + new_name, new_qty only if a new qty is said, new_unit if said), action="update_qty" (target + new_qty). Any NEW items to add in the same message go in "items".
    - In edits.target use the line number (digits only) from DRAFT_ITEMS when the user refers by position (convert ordinals: الأول/أول=1، التاني/الثاني=2، التالت/الثالث=3، الرابع=4، الخامس=5، السادس=6، السابع=7، التامن/الثامن=8، التاسع=9، العاشر=10، الأخير=last line) or when the spoken name clearly matches a listed item; otherwise use the item name.
    - If user only adds items or specifies missing supplier/customer/payment (e.g. "زود 4 أموكسيل", "دي من شركة النيل آجل"), return the matching draft intent (keeping type from session if not changed).
14. Batch / expiry queries (e.g. "تقرير الصلاحيات", "الباتشات المنتهية", "القريبة من الانتهاء", "صلاحيات خلال 60 يوم", "باتشات بنادول", "باتش LOT-123"): return intent="batch_report", set item_name (if asking batches of a specific item), batch_number (if asking by lot/batch code), batch_filter ("expired"|"expiring_soon"|"available"|"all"), and warning_days (integer if user mentions days).
15. Sales rep customers / pharmacies & debts queries (e.g. "صيدلياتي", "عملائي", "مديونيات صيدلياتي", "ديون عملائي", "صيدليات المندوب أحمد"): return intent="rep_customers", set rep_name if a specific rep is named, and party_name if asking about a specific pharmacy under the rep.
16. Sales rep commissions, rates, dues, or account statement queries (e.g. "نسبتي", "عمولاتي", "مستحقاتي", "كشف حسابي", "كم لي عند الشركة", "مستحقات المندوب أحمد", "تقرير المناديب"): return intent="rep_statement", set rep_section="statement" for detailed statement/movements ("كشف حساب", "حركات") or "commissions" for rates/dues/performance, set rep_name if a specific rep is named, and period (default this_month, or "all" if user asks for full/all-time statement).
17. If user asks for instructions, commands or help, return intent="help_menu".
18. Greetings, thanks, pleasantries or chit-chat with no business request (e.g. "يا زول كيفك", "الله يديك العافية", "تمام شكرا") -> intent="small_talk".
19. When [LAST_QUERY] is present and the new message is a short follow-up that lacks its own subject (e.g. "وأمس؟", "طيب فرع بحري", "والشهر الماضي؟", "وكم رصيده؟"), reuse the intent and missing fields from LAST_QUERY and change only what the user changed. If the message is a complete new request, ignore LAST_QUERY.
20. If the request is genuinely ambiguous between two or more intents or targets, return intent="unknown" and set "clarify_question" to ONE short question in light Sudanese Arabic that offers the concrete options (e.g. "تقصد *رصيد الصنف* بنادول ولا *رصيد العميل* بنادول؟"). Never ask yes/no questions and never include numbers, amounts or dates in clarify_question. If you cannot guess any options, set clarify_question=null.
21. Return JSON only. No explanations.
PROMPT;
    }

    /**
     * تنظيف وضبط مدخلات الرسالة (مع السماح بمسودات الفواتير متعددة الأسطر ومحتوى المستندات الطويلة)
     */
    protected function sanitizeInput(string $text, int $maxLength = 800): string
    {
        $text = preg_replace('/\R+/u', "\n", $text);
        $text = preg_replace('/[ \t]+/u', ' ', (string) $text);

        return trim(mb_substr((string) $text, 0, $maxLength));
    }
}