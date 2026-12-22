<?php

namespace App\Jobs;

use App\Services\WhatsApp\IntentParsingService;
use App\Services\WhatsApp\PendingActionStoreService;
use App\Services\WhatsApp\ReportManagerService;
use App\Services\WhatsApp\WhatsAppConversationMemoryService;
use App\Services\WhatsApp\WhatsAppDraftSessionService;
use App\Services\WhatsApp\WhatsAppPersonaService;
use App\Services\WhatsApp\WhatsAppResponseService;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessWhatsAppMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * السماح بإعادة الجدولة فقط عند انتظار قفل تسلسل رسائل نفس المستخدم،
     * بينما أي استثناء حقيقي يوقف المهمة بعد مرة واحدة لمنع تكرار استهلاك التوكن.
     *
     * @var int
     */
    public $tries = 0;

    /**
     * @var int
     */
    public $maxExceptions = 1;

    /**
     * مهلة تنفيذ الوظيفة بالثواني (أقل من queue retry_after = 90 لمنع التكرار)
     *
     * @var int
     */
    public $timeout = 60;

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(2);
    }

    /**
     * تسلسل رسائل نفس الرقم حتى تُدمج الرسائل الصوتية المتتالية في نفس جلسة المسودة بلا سباق تزامن.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        $digits = (string) preg_replace('/[^0-9]/', '', $this->senderPhone);
        $lockId = $digits !== '' ? $digits : md5($this->senderPhone);

        return [
            (new WithoutOverlapping("wa_user_{$lockId}"))
                ->releaseAfter(3)
                ->expireAfter(75),
        ];
    }

    /**
     * إنشاء كائن المهمة
     *
     * @param  array{download_url: string, category: string, mime_type: string, filename: string, size: int}|null  $media
     */
    public function __construct(
        public string $senderPhone,
        public string $messageText,
        public string $messageId,
        public string $replyTo = '',
        public ?array $media = null,
    ) {}

    /**
     * تنفيذ معالجة الرسالة والاستعلام أو الوسائط
     */
    public function handle(
        IntentParsingService $intentParser,
        ReportManagerService $reportManager,
        WhatsAppResponseService $whatsappResponse,
        WhatsAppUserResolverService $userResolver,
        ?PendingActionStoreService $pendingActions = null,
        ?WhatsAppDraftSessionService $draftSessions = null
    ): void {
        $pendingActions ??= app(PendingActionStoreService::class);
        $draftSessions  ??= app(WhatsAppDraftSessionService::class);
        $tempFilePath     = null;
        $activeSession    = $draftSessions->get($this->senderPhone);

        try {
            // 0. التحقق المبكر من أوامر الجلسة السريعة والردود المعلقة (0 توكن)
            if ($this->media === null) {
                $peekedPending = $pendingActions->get($this->senderPhone);

                // أوامر الجلسة السريعة (ملخص / احذف / عدل الكمية / كاش-آجل-بنك / حفظ / إلغاء)
                if ($activeSession !== null) {
                    $quickCmd = $draftSessions->parseQuickSessionCommand($this->messageText);
                    if ($quickCmd !== null) {
                        $handled = $this->handleQuickSessionCommand(
                            $quickCmd,
                            $activeSession,
                            $peekedPending,
                            $pendingActions,
                            $draftSessions,
                            $reportManager,
                            $whatsappResponse,
                            $userResolver
                        );
                        if ($handled) {
                            return;
                        }
                    }
                }

                if ($peekedPending !== null) {
                    if ($pendingActions->isCancelCommand($this->messageText)) {
                        $pendingActions->pull($this->senderPhone);
                        $draftSessions->forget($this->senderPhone);
                        $whatsappResponse->sendTextMessage(
                            $this->senderPhone,
                            '❎ تمام، لغيت المسودة. رسّل طلب جديد متى ما حبيت.',
                            $this->replyTo,
                            $this->messageId
                        );
                        return;
                    }

                    $stage = (string) ($peekedPending['stage'] ?? 'confirm_draft');

                    if ($stage === 'confirm_item_draft') {
                        $trimmedCmd = trim((string) preg_replace('/\s+/u', ' ', $this->messageText));

                        if (preg_match('/^(?:تأكيد|تاكيد|اعتماد|اعتمد)\s+(?:و\s*)?(?:تفعيل|فعّل|فعل)$/iu', $trimmedCmd)) {
                            $pending = $pendingActions->pull($this->senderPhone);
                            if ($pending !== null) {
                                $this->executePendingItemAction($pending, true, $reportManager, $whatsappResponse, $userResolver);
                                return;
                            }
                        } elseif ($pendingActions->isConfirmCommand($trimmedCmd)) {
                            $pending = $pendingActions->pull($this->senderPhone);
                            if ($pending !== null) {
                                $this->executePendingItemAction($pending, false, $reportManager, $whatsappResponse, $userResolver);
                                return;
                            }
                        } elseif (preg_match('/^(?:تصنيف|قسم|فئة)\s+(.+)$/iu', $trimmedCmd, $cm)) {
                            $pending = $pendingActions->pull($this->senderPhone);
                            if ($pending !== null) {
                                $this->rerenderPendingItemWithCategory(
                                    $pending,
                                    trim($cm[1]),
                                    $reportManager,
                                    $whatsappResponse,
                                    $userResolver
                                );
                                return;
                            }
                        } else {
                            $pendingActions->forget($this->senderPhone);
                        }
                    } elseif ($stage === 'awaiting_invoice_type') {
                        if ($this->isStandardQueryOrHelp($this->messageText)) {
                            // نبقي الجلسة المفتوحة حية عند الاستعلامات القرائية السريعة
                            $pendingActions->forget($this->senderPhone);
                        } else {
                            $switch = $this->parseDraftTypeSwitchCommand($this->messageText);
                            if ($switch !== null) {
                                $pending = $pendingActions->pull($this->senderPhone);
                                if ($pending !== null) {
                                    $this->routeDraftWithSelectedType(
                                        $pending,
                                        $switch['type'],
                                        $switch['party'],
                                        $switch['payment_type'],
                                        $reportManager,
                                        $whatsappResponse,
                                        $userResolver
                                    );
                                    return;
                                }
                            }
                        }
                    } elseif ($stage === 'awaiting_party' || $stage === 'awaiting_customer') {
                        if ($this->isStandardQueryOrHelp($this->messageText)) {
                            $pendingActions->forget($this->senderPhone);
                        } else {
                            $switch = $this->parseDraftTypeSwitchCommand($this->messageText);
                            if ($switch !== null) {
                                $pending = $pendingActions->pull($this->senderPhone);
                                if ($pending !== null) {
                                    $this->routeDraftWithSelectedType(
                                        $pending,
                                        $switch['type'],
                                        $switch['party'],
                                        $switch['payment_type'],
                                        $reportManager,
                                        $whatsappResponse,
                                        $userResolver
                                    );
                                    return;
                                }
                            } elseif ($this->looksLikeShortPartyReply($this->messageText)) {
                                $pending = $pendingActions->pull($this->senderPhone);
                                if ($pending !== null) {
                                    $this->completeAwaitingPartyDraft(
                                        $pending,
                                        $this->messageText,
                                        $reportManager,
                                        $whatsappResponse,
                                        $userResolver
                                    );
                                    return;
                                }
                            }
                        }
                    } elseif ($pendingActions->isConfirmCommand($this->messageText)) {
                        $pending = $pendingActions->pull($this->senderPhone);
                        $draftSessions->forget($this->senderPhone);
                        if ($pending !== null) {
                            $this->executePendingAction($pending, $reportManager, $whatsappResponse, $userResolver);
                            return;
                        }
                    } else {
                        $switch = $this->parseDraftTypeSwitchCommand($this->messageText);
                        if ($switch !== null && !empty($peekedPending['data']['raw_items'])) {
                            $pending = $pendingActions->pull($this->senderPhone);
                            if ($pending !== null) {
                                $this->routeDraftWithSelectedType(
                                    $pending,
                                    $switch['type'],
                                    $switch['party'],
                                    $switch['payment_type'],
                                    $reportManager,
                                    $whatsappResponse,
                                    $userResolver
                                );
                                return;
                            }
                        }

                        // لا نمسح جلسة المسودة المفتوحة: قد تكون الرسالة إضافة صنف جديد أو استعلاماً جانبياً
                        if ($activeSession === null) {
                            $pendingActions->forget($this->senderPhone);
                        }
                    }
                }
            }

            // 1. فحص مبكر لهوية المرسل قبل تنزيل الوسائط أو استدعاء Gemini لمنع هدر الرصيد
            if ($this->media !== null) {
                $earlyUser = $userResolver->resolveByPhone($this->senderPhone);
                if ($earlyUser === null && $userResolver->hasAnyConfiguredPhones()) {
                    $whatsappResponse->sendTextMessage(
                        $this->senderPhone,
                        "⛔ رقمك ده غير مرتبط بحساب مستخدم في النظام.\nكلّم الإدارة يضيفوه من شاشة المستخدمين.",
                        $this->replyTo,
                        $this->messageId
                    );
                    return;
                }
            }

            // 2. تنزيل الوسائط المؤقتة من البوابة المركزية عند وجودها وحذفها تلقائياً في finally
            $localMedia = null;
            if ($this->media !== null) {
                $localMedia = $this->downloadGatewayMedia($this->media);
                if ($localMedia === null) {
                    $whatsappResponse->sendTextMessage(
                        $this->senderPhone,
                        '⚠️ ما قدرت أنزّل الملف، ممكن صلاحيته انتهت. رسّله تاني لو سمحت.',
                        $this->replyTo,
                        $this->messageId
                    );
                    return;
                }
                $tempFilePath = $localMedia['path'];
            }

            // 3. تحليل النية واستخراج المقاصد (المسار السريع أو DeepSeek / Hybrid / Gemini مع سياق الجلسة المفتوحة)
            $parsedIntent = $intentParser->parseIntent($this->messageText, $this->senderPhone, $localMedia, $activeSession);

            if (!$parsedIntent) {
                $parsedIntent = ['intent' => 'unknown'];
            }

            // رسالة مباشرة عند عدم دعم/تفعيل الوسائط في الباقة الحالية
            if (($parsedIntent['intent'] ?? '') === 'unsupported_media' && !empty($parsedIntent['_message'])) {
                $whatsappResponse->sendTextMessage(
                    $this->senderPhone,
                    (string) $parsedIntent['_message'],
                    $this->replyTo,
                    $this->messageId
                );
                return;
            }

            // رسالة مختصرة وواضحة عند تعذر قراءة صورة مشوشة أو صوت غير واضح بدلاً من قائمة التعليمات الطويلة
            if ($this->media !== null && ($parsedIntent['intent'] ?? 'unknown') === 'unknown') {
                $whatsappResponse->sendTextMessage(
                    $this->senderPhone,
                    "⚠️ ما قدرت أقرأ المرفق بوضوح.\nرسّل صورة أوضح أو سجّل الصوت تاني، أو اكتب الطلب كتابة.",
                    $this->replyTo,
                    $this->messageId
                );
                return;
            }

            $parsedIntent['sender_phone']    = $this->senderPhone;
            $parsedIntent['raw_message']     = $this->messageText;
            $parsedIntent['_has_open_draft'] = $activeSession !== null;

            // تنبيه قصير عند قص الرسالة النصية الطويلة جداً حتى لا تضيع أصناف دون علم المستخدم
            if (!empty($parsedIntent['_input_truncated'])) {
                $whatsappResponse->sendTextMessage(
                    $this->senderPhone,
                    'ℹ️ رسالتك طويلة شديد، فقريت أول ' . number_format(IntentParsingService::MAX_TEXT_CHARS) . " حرف بس.\nلو في أصناف ناقصة رسّلها في رسالة تانية.",
                    $this->replyTo,
                    $this->messageId . '_trunc'
                );
            }

            // 4. التحقق من هوية المستخدم وصلاحيات Spatie الخاصة به
            $intentName = (string) ($parsedIntent['intent'] ?? 'unknown');
            $auth       = $userResolver->authorizeIntent($this->senderPhone, $intentName);

            if (!$auth['allowed']) {
                $whatsappResponse->sendTextMessage(
                    $this->senderPhone,
                    (string) $auth['reason'],
                    $this->replyTo,
                    $this->messageId
                );

                return;
            }

            $parsedIntent['user'] = $auth['user'];

            // 4.5 معالجة أوامر ودمج جلسة المسودة المفتوحة (بما في ذلك الرسائل الصوتية والصور المتفرقة!)
            if ($activeSession !== null) {
                $sessionHandled = $this->handleActiveSessionIntent(
                    $intentName,
                    $parsedIntent,
                    $activeSession,
                    $pendingActions,
                    $draftSessions,
                    $reportManager,
                    $whatsappResponse,
                    $userResolver
                );

                if ($sessionHandled) {
                    return;
                }
            }

            // 5. استعلام قاعدة البيانات وتوليد التقرير أو المسودة المطلوبة عبر المعالج المسجل
            $reportResult = $reportManager->generateReport($parsedIntent);

            // حفظ آخر استعلام قرائي كسياق للأسئلة المتابِعة ("وأمس؟"، "طيب فرع بحري")
            app(WhatsAppConversationMemoryService::class)->remember($this->senderPhone, $parsedIntent);

            // إذا كان هناك جلسة مسودة مفتوحة وأرسل المستخدم استعلاماً قرائياً وسط الفاتورة، نبقِ الجلسة حية ونذكّره بها
            if ($activeSession !== null && !in_array($intentName, WhatsAppUserResolverService::WRITE_INTENTS, true)) {
                $openCount     = count($activeSession['items'] ?? []);
                $reportResult .= "\n\n📌 لسه عندك مسودة مفتوحة ({$openCount} صنف)\nزيد أصناف أو رسّل *تأكيد* أو *إلغاء*";
            }

            // 6. إرسال التقرير النهائي عبر البوابة المركزية للواتساب
            $whatsappResponse->sendTextMessage($this->senderPhone, $reportResult, $this->replyTo, $this->messageId);

        } catch (Throwable $e) {
            Log::error('❌ [WA-Queue] فشل معالجة رسالة الواتساب', [
                'message_id'   => $this->messageId,
                'sender_phone' => $this->senderPhone,
                'message_text' => $this->messageText,
                'has_media'    => $this->media !== null,
                'error'        => $e->getMessage(),
                'trace'        => $e->getTraceAsString(),
            ]);

            $whatsappResponse->sendTextMessage(
                $this->senderPhone,
                app(WhatsAppPersonaService::class)->genericFailureReply(),
                $this->replyTo,
                $this->messageId . '_err'
            );
        } finally {
            if ($tempFilePath !== null && is_file($tempFilePath)) {
                @unlink($tempFilePath);
            }
        }
    }

    /**
     * تنفيذ إجراء معلّق بعد تأكيد المستخدم الذري (مع إعادة فحص الصلاحية).
     *
     * @param  array<string, mixed>  $pending
     */
    protected function executePendingAction(
        array $pending,
        ReportManagerService $reportManager,
        WhatsAppResponseService $whatsappResponse,
        WhatsAppUserResolverService $userResolver
    ): void {
        $intentName = (string) ($pending['intent'] ?? 'unknown');
        $auth       = $userResolver->authorizeIntent($this->senderPhone, $intentName);

        if (!$auth['allowed']) {
            $whatsappResponse->sendTextMessage(
                $this->senderPhone,
                (string) $auth['reason'],
                $this->replyTo,
                $this->messageId
            );
            return;
        }

        $payload = [
            'intent'          => $intentName,
            'sender_phone'    => $this->senderPhone,
            'user'            => $auth['user'],
            'confirmed_draft' => $pending['data'] ?? null,
        ];

        $result = $reportManager->generateReport($payload);
        $whatsappResponse->sendTextMessage($this->senderPhone, $result, $this->replyTo, $this->messageId);
    }

    /**
     * تنفيذ حفظ صنف جديد معلّق بعد التأكيد (غير مفعّل أو مفعّل للمدير).
     *
     * @param  array<string, mixed>  $pending
     */
    protected function executePendingItemAction(
        array $pending,
        bool $activateImmediately,
        ReportManagerService $reportManager,
        WhatsAppResponseService $whatsappResponse,
        WhatsAppUserResolverService $userResolver
    ): void {
        $auth = $userResolver->authorizeIntent($this->senderPhone, 'create_item_draft');
        if (!$auth['allowed']) {
            $whatsappResponse->sendTextMessage(
                $this->senderPhone,
                (string) $auth['reason'],
                $this->replyTo,
                $this->messageId
            );
            return;
        }

        $payload = [
            'intent'               => 'create_item_draft',
            'sender_phone'         => $this->senderPhone,
            'user'                 => $auth['user'],
            'confirmed_item'       => $pending['data'] ?? null,
            'activate_immediately' => $activateImmediately,
        ];

        $result = $reportManager->generateReport($payload);
        $whatsappResponse->sendTextMessage($this->senderPhone, $result, $this->replyTo, $this->messageId);
    }

    /**
     * تحديث التصنيف داخل معاينة الصنف الجديد المعلقة بـ 0 توكن.
     *
     * @param  array<string, mixed>  $pending
     */
    protected function rerenderPendingItemWithCategory(
        array $pending,
        string $categoryName,
        ReportManagerService $reportManager,
        WhatsAppResponseService $whatsappResponse,
        WhatsAppUserResolverService $userResolver
    ): void {
        $auth = $userResolver->authorizeIntent($this->senderPhone, 'create_item_draft');
        if (!$auth['allowed']) {
            $whatsappResponse->sendTextMessage(
                $this->senderPhone,
                (string) $auth['reason'],
                $this->replyTo,
                $this->messageId
            );
            return;
        }

        $data = is_array($pending['data'] ?? null) ? $pending['data'] : [];
        $payload = [
            'intent'        => 'create_item_draft',
            'sender_phone'  => $this->senderPhone,
            'user'          => $auth['user'],
            'item_name'     => $data['name'] ?? '',
            'category_name' => $categoryName,
            'unit_name'     => $data['unit_label'] ?? null,
            'barcode'       => $data['barcode'] ?? null,
            'cost'          => $data['cost'] ?? 0,
            'selling_price' => $data['selling_price'] ?? 0,
            'expiry_date'   => $data['expiry_date'] ?? null,
            'item_type'     => $data['item_type'] ?? 'product',
            '_input_source' => $data['input_source'] ?? 'text',
        ];

        $result = $reportManager->generateReport($payload);
        $whatsappResponse->sendTextMessage($this->senderPhone, $result, $this->replyTo, $this->messageId);
    }

    /**
     * استكمال مسودة مستخرجة بعد اختيار المستخدم النوع (مبيعات/مشتريات) أو التحويل من داخل المعاينة (0 توكن).
     *
     * @param  array<string, mixed>  $pending
     */
    protected function routeDraftWithSelectedType(
        array $pending,
        string $selectedType,
        ?string $overrideParty,
        ?string $overridePayment,
        ReportManagerService $reportManager,
        WhatsAppResponseService $whatsappResponse,
        WhatsAppUserResolverService $userResolver
    ): void {
        $intentName = $selectedType === 'purchase' ? 'create_purchase_draft' : 'create_sale_draft';
        $auth       = $userResolver->authorizeIntent($this->senderPhone, $intentName);

        if (!$auth['allowed']) {
            $whatsappResponse->sendTextMessage(
                $this->senderPhone,
                (string) $auth['reason'],
                $this->replyTo,
                $this->messageId
            );
            return;
        }

        $data  = is_array($pending['data'] ?? null) ? $pending['data'] : [];
        $items = $data['raw_items'] ?? $data['items'] ?? [];
        $party = ($overrideParty !== null && $overrideParty !== '')
            ? $overrideParty
            : ($data['party_name'] ?? null);

        $payload = [
            'intent'                 => $intentName,
            'sender_phone'           => $this->senderPhone,
            'raw_message'            => $this->messageText,
            'user'                   => $auth['user'],
            'customer_name'          => $selectedType === 'sale' ? $party : null,
            'supplier_name'          => $selectedType === 'purchase' ? $party : null,
            'payment_type'           => $overridePayment ?? ($data['payment_type'] ?? null),
            'currency_code'          => $data['currency_code'] ?? null,
            'items'                  => $items,
            'transcript'             => $data['transcript'] ?? null,
            '_input_source'          => $data['input_source'] ?? 'document',
            '_requires_confirmation' => true,
        ];

        $result = $reportManager->generateReport($payload);
        $whatsappResponse->sendTextMessage($this->senderPhone, $result, $this->replyTo, $this->messageId);
    }

    /**
     * استكمال مسودة مستخرجة بعد إرسال المستخدم لاسم العميل أو المورد في رسالة منفصلة (0 توكن).
     *
     * @param  array<string, mixed>  $pending
     */
    protected function completeAwaitingPartyDraft(
        array $pending,
        string $replyText,
        ReportManagerService $reportManager,
        WhatsAppResponseService $whatsappResponse,
        WhatsAppUserResolverService $userResolver
    ): void {
        $data       = is_array($pending['data'] ?? null) ? $pending['data'] : [];
        $isPurchase = (($pending['intent'] ?? '') === 'create_purchase_draft')
            || (($data['invoice_type'] ?? '') === 'purchase');
        $intentName = $isPurchase ? 'create_purchase_draft' : 'create_sale_draft';

        $auth = $userResolver->authorizeIntent($this->senderPhone, $intentName);
        if (!$auth['allowed']) {
            $whatsappResponse->sendTextMessage(
                $this->senderPhone,
                (string) $auth['reason'],
                $this->replyTo,
                $this->messageId
            );
            return;
        }

        $parsedFollow = $this->extractCustomerAndPaymentFromReply($replyText, $data['payment_type'] ?? null);

        $payload = [
            'intent'                 => $intentName,
            'sender_phone'           => $this->senderPhone,
            'raw_message'            => $replyText,
            'user'                   => $auth['user'],
            'customer_name'          => $isPurchase ? null : $parsedFollow['customer_name'],
            'supplier_name'          => $isPurchase ? $parsedFollow['customer_name'] : null,
            'payment_type'           => $parsedFollow['payment_type'],
            'currency_code'          => $data['currency_code'] ?? null,
            'items'                  => $data['items'] ?? [],
            'transcript'             => $data['transcript'] ?? null,
            '_input_source'          => $data['input_source'] ?? 'document',
            '_requires_confirmation' => true,
        ];

        $result = $reportManager->generateReport($payload);
        $whatsappResponse->sendTextMessage($this->senderPhone, $result, $this->replyTo, $this->messageId);
    }

    /**
     * تحليل أمر اختيار أو تحويل نوع المسودة (مثال: "1", "2", "مشتريات شركة النيل آجل", "مبيعات صيدلية الأمل").
     *
     * @return array{type: string, party: ?string, payment_type: ?string}|null
     */
    protected function parseDraftTypeSwitchCommand(string $text): ?array
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($clean === '') {
            return null;
        }

        $type = null;
        $rest = '';

        if (preg_match('/^(?:1|مبيعات|بيع)(?:\s+(?!اليوم|أمس|امس|هذا|الاسبوع|الأسبوع|الشهر|الماضي|فرع)(.+))?$/iu', $clean, $m)) {
            $type = 'sale';
            $rest = trim((string) ($m[1] ?? ''));
        } elseif (preg_match('/^(?:2|مشتريات|شراء|فاتورة\s+مشتريات)(?:\s+(.+))?$/iu', $clean, $m)) {
            $type = 'purchase';
            $rest = trim((string) ($m[1] ?? ''));
        }

        if ($type === null) {
            return null;
        }

        if ($rest === '') {
            return ['type' => $type, 'party' => null, 'payment_type' => null];
        }

        $parsed = $this->extractCustomerAndPaymentFromReply($rest, null);
        $party  = trim((string) preg_replace('/^(?:من|لـ|ل)\s*/u', '', $parsed['customer_name']));

        return [
            'type'         => $type,
            'party'        => $party !== '' ? $party : null,
            'payment_type' => $parsed['payment_type'],
        ];
    }

    /**
     * استخلاص اسم العميل/المورد وطريقة الدفع الاختيارية من رد نصي قصير (مثل: "دي لصيدلية الشفاء آجل").
     *
     * @return array{customer_name: string, payment_type: ?string}
     */
    protected function extractCustomerAndPaymentFromReply(string $text, ?string $defaultPayment): array
    {
        $clean   = trim((string) preg_replace('/\s+/u', ' ', $text));
        $payment = $defaultPayment;

        if (preg_match('/\b(كاش|نقدي|نقدا|نقداً|cash)\b/iu', $clean)) {
            $payment = 'cash';
            $clean   = trim((string) preg_replace('/\b(كاش|نقدي|نقدا|نقداً|cash)\b/iu', '', $clean));
        } elseif (preg_match('/\b(آجل|اجل|أجل|ذمم|credit)\b/iu', $clean)) {
            $payment = 'credit';
            $clean   = trim((string) preg_replace('/\b(آجل|اجل|أجل|ذمم|credit)\b/iu', '', $clean));
        } elseif (preg_match('/\b(بنك|بنكك|شبكة|تحويل|بطاقة|card)\b/iu', $clean)) {
            $payment = 'card';
            $clean   = trim((string) preg_replace('/\b(بنك|بنكك|شبكة|تحويل|بطاقة|card)\b/iu', '', $clean));
        }

        // إزالة العبارات التمهيدية الشائعة أمام اسم العميل/المورد دون المساس بالأسماء التي تبدأ بحرف اللام (مثل لؤي)
        $clean = (string) preg_replace(
            '/^(?:(?:دي|هذه|هذي|هاي|الفاتورة|الطلبية|فاتورة|طلبية)\s+)*(?:(?:للعميل|لعميل|العميل|عميل|للمورد|لمورد|المورد|مورد|من|لـ)\s+|ل(?=(?:صيدلية|شركة|متجر|مركز|مستشفى|مكتبة|سوبرماركت|مؤسسة|محل)))/u',
            '',
            $clean
        );
        $clean = trim((string) preg_replace('/[:\-،,]+$/u', '', trim($clean)));

        return [
            'customer_name' => $clean,
            'payment_type'  => $payment,
        ];
    }

    protected function isStandardQueryOrHelp(string $text): bool
    {
        $trimmed = trim((string) preg_replace('/\s+/u', ' ', $text));

        return (bool) preg_match(
            '/^(التعليمات|تعليمات|مساعدة|الأوامر|الاوامر|القائمة|help|menu|\?|؟|مبيعات\s+(?:اليوم|أمس|امس|هذا|الاسبوع|الأسبوع|الشهر|الماضي|فرع).*|مصروفات\s+.+|السيولة|الكاش|النواقص|ديون العملاء|مستحقات الموردين|(?:سعر\s+وتوفر|توفر\s+وسعر|استعلام\s+صنف|رصيد|باتشات|تشغيلات|باتش|تشغيلة|تشغيله)\s+.+|تقرير الصلاحيات|الصلاحيات|الباتشات المنتهية|التشغيلات المنتهية|القريبة من الانتهاء|صيدلياتي|عملائي|مديونيات صيدلياتي|ديون صيدلياتي|نسبتي|عمولاتي.*|مستحقاتي.*|كشف حسابي.*|تقرير المناديب.*|صيدليات المناديب)$/iu',
            $trimmed
        );
    }

    /**
     * التحقق من أن الرد القصير يشبه اسم عميل/مورد وليس إضافة صنف جديد بكمية.
     */
    protected function looksLikeShortPartyReply(string $text): bool
    {
        $trimmed = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($trimmed === '' || mb_strlen($trimmed) > 80) {
            return false;
        }

        // إذا احتوى على أسطر متعددة أو كلمات إضافة/تعديل (حتى مع واو العطف مثل: وزود، وكمان، وضيف) يُمرر للذكاء الاصطناعي لدمجه
        if (str_contains($trimmed, "\n") || preg_match('/(?:^|\s)و?(?:زود|زوّد|اضف|أضف|ضيف|كمان|ايضا|أيضاً|احذف|عدل|عدّل|غير|غيّر)(?:\s|$)/iu', $trimmed)) {
            return false;
        }

        if (preg_match('/\d+\s+(?:علبة|علبه|شريط|كرتونة|كرتونه|باكت|قطعة|قطعه|حبة|حبه)/iu', $trimmed)) {
            return false;
        }

        return true;
    }

    /**
     * تنفيذ أوامر الجلسة السريعة (0 توكن) قبل استدعاء الذكاء الاصطناعي.
     *
     * @param  array<string, mixed>  $quickCmd
     * @param  array<string, mixed>  $activeSession
     * @param  array<string, mixed>|null  $peekedPending
     */
    protected function handleQuickSessionCommand(
        array $quickCmd,
        array $activeSession,
        ?array $peekedPending,
        PendingActionStoreService $pendingActions,
        WhatsAppDraftSessionService $draftSessions,
        ReportManagerService $reportManager,
        WhatsAppResponseService $whatsappResponse,
        WhatsAppUserResolverService $userResolver
    ): bool {
        $action = (string) ($quickCmd['action'] ?? '');

        if ($action === 'cancel') {
            $pendingActions->forget($this->senderPhone);
            $draftSessions->forget($this->senderPhone);
            $whatsappResponse->sendTextMessage(
                $this->senderPhone,
                '❎ تمام، لغيت المسودة المفتوحة. ابدأ فاتورة جديدة متى ما حبيت.',
                $this->replyTo,
                $this->messageId
            );
            return true;
        }

        if ($action === 'confirm') {
            if ($peekedPending !== null && ($peekedPending['stage'] ?? '') === 'confirm_draft') {
                $pending = $pendingActions->pull($this->senderPhone);
                $draftSessions->forget($this->senderPhone);
                if ($pending !== null) {
                    $this->executePendingAction($pending, $reportManager, $whatsappResponse, $userResolver);
                    return true;
                }
            }

            // إذا كانت بيانات المسودة مكتملة وانتهت مهلة التأكيد (5 د) بينما الجلسة حية، نجدّد المعاينة بدلاً من رسالة مضللة
            if (!empty($activeSession['invoice_type']) && !empty($activeSession['party_name'])) {
                $this->renderSessionDraft(
                    $activeSession,
                    $reportManager,
                    $whatsappResponse,
                    $userResolver,
                    false,
                    '⌛ مهلة التأكيد انتهت فحدّثت ليك المعاينة، رسّل *تأكيد* للحفظ.'
                );
                return true;
            }

            // لا يمكن الحفظ قبل تحديد النوع واسم العميل/المورد
            $reply = empty($activeSession['invoice_type'])
                ? "⚠️ لسه ما حددت نوع الفاتورة.\nرسّل `مبيعات [اسم العميل]` أو `مشتريات [اسم المورد]`، أو `إلغاء`."
                : '⚠️ لسه ما حددت اسم ' . ($activeSession['invoice_type'] === 'purchase' ? 'المورد' : 'العميل') . ".\nرسّله لي عشان أكمّل المعاينة وبعدها `تأكيد`.";
            $whatsappResponse->sendTextMessage($this->senderPhone, $reply, $this->replyTo, $this->messageId);
            return true;
        }

        if ($action === 'summary') {
            $this->renderSessionDraft($activeSession, $reportManager, $whatsappResponse, $userResolver, true);
            return true;
        }

        if ($action === 'remove') {
            $res = $draftSessions->removeItem($activeSession['items'] ?? [], (string) ($quickCmd['selector'] ?? ''));
            if ($res['removed'] === null) {
                $whatsappResponse->sendTextMessage(
                    $this->senderPhone,
                    '⚠️ ما لقيت الصنف ده في المسودة. رسّل `ملخص` عشان تشوف أرقام الأصناف.',
                    $this->replyTo,
                    $this->messageId
                );
                return true;
            }

            if (empty($res['items'])) {
                $pendingActions->forget($this->senderPhone);
                $draftSessions->forget($this->senderPhone);
                $whatsappResponse->sendTextMessage(
                    $this->senderPhone,
                    "🗑️ حذفت *{$res['removed']}* والمسودة بقت فاضية فقفلتها.",
                    $this->replyTo,
                    $this->messageId
                );
                return true;
            }

            $activeSession['items'] = $res['items'];
            $draftSessions->put($this->senderPhone, $activeSession);
            $this->renderSessionDraft($activeSession, $reportManager, $whatsappResponse, $userResolver, false, "🗑️ حذفت *{$res['removed']}*");
            return true;
        }

        if ($action === 'replace') {
            $res = $draftSessions->replaceItem(
                $activeSession['items'] ?? [],
                (string) ($quickCmd['selector'] ?? ''),
                (string) ($quickCmd['new_name'] ?? '')
            );
            if ($res['replaced'] === null) {
                $whatsappResponse->sendTextMessage(
                    $this->senderPhone,
                    '⚠️ ما لقيت الصنف الداير تبدّله في المسودة. رسّل `ملخص` عشان تشوف أرقام الأصناف.',
                    $this->replyTo,
                    $this->messageId
                );
                return true;
            }

            $activeSession['items'] = $res['items'];
            $draftSessions->put($this->senderPhone, $activeSession);
            $this->renderSessionDraft($activeSession, $reportManager, $whatsappResponse, $userResolver, false, "✏️ بدّلت *{$res['replaced']}* بـ *{$res['with']}*");
            return true;
        }

        if ($action === 'update_qty') {
            $res = $draftSessions->updateItemQty(
                $activeSession['items'] ?? [],
                (string) ($quickCmd['selector'] ?? ''),
                (float) ($quickCmd['qty'] ?? 0)
            );
            if ($res['updated'] === null) {
                $whatsappResponse->sendTextMessage(
                    $this->senderPhone,
                    '⚠️ ما لقيت الصنف الداير تعدّل كميته في المسودة. رسّل `ملخص` عشان تشوف أرقام الأصناف.',
                    $this->replyTo,
                    $this->messageId
                );
                return true;
            }

            $activeSession['items'] = $res['items'];
            $draftSessions->put($this->senderPhone, $activeSession);
            $this->renderSessionDraft($activeSession, $reportManager, $whatsappResponse, $userResolver, false, "✏️ عدّلت كمية *{$res['updated']}*");
            return true;
        }

        if ($action === 'set_payment') {
            $activeSession['payment_type'] = (string) $quickCmd['payment_type'];
            $draftSessions->put($this->senderPhone, $activeSession);
            $this->renderSessionDraft($activeSession, $reportManager, $whatsappResponse, $userResolver);
            return true;
        }

        return false;
    }

    /**
     * معالجة النيات الذكية (صوت / صورة / نص) الواردة أثناء وجود جلسة مسودة مفتوحة.
     *
     * @param  array<string, mixed>  $parsedIntent
     * @param  array<string, mixed>  $activeSession
     */
    protected function handleActiveSessionIntent(
        string $intentName,
        array $parsedIntent,
        array $activeSession,
        PendingActionStoreService $pendingActions,
        WhatsAppDraftSessionService $draftSessions,
        ReportManagerService $reportManager,
        WhatsAppResponseService $whatsappResponse,
        WhatsAppUserResolverService $userResolver
    ): bool {
        if ($intentName === 'draft_session_cancel') {
            $pendingActions->forget($this->senderPhone);
            $draftSessions->forget($this->senderPhone);
            $whatsappResponse->sendTextMessage(
                $this->senderPhone,
                '❎ تمام، لغيت المسودة المفتوحة.',
                $this->replyTo,
                $this->messageId
            );
            return true;
        }

        if ($intentName === 'draft_session_edit') {
            return $this->applySessionEdits(
                $parsedIntent,
                $activeSession,
                $pendingActions,
                $draftSessions,
                $reportManager,
                $whatsappResponse,
                $userResolver
            );
        }

        if ($intentName === 'draft_session_confirm') {
            $peeked = $pendingActions->get($this->senderPhone);
            if ($peeked !== null && ($peeked['stage'] ?? '') === 'confirm_draft') {
                $pending = $pendingActions->pull($this->senderPhone);
                $draftSessions->forget($this->senderPhone);
                if ($pending !== null) {
                    $this->executePendingAction($pending, $reportManager, $whatsappResponse, $userResolver);
                    return true;
                }
            }

            $this->renderSessionDraft($activeSession, $reportManager, $whatsappResponse, $userResolver);
            return true;
        }

        if ($intentName === 'draft_session_remove') {
            return $this->handleQuickSessionCommand(
                ['action' => 'remove', 'selector' => (string) ($parsedIntent['target_item'] ?? '')],
                $activeSession,
                $pendingActions->get($this->senderPhone),
                $pendingActions,
                $draftSessions,
                $reportManager,
                $whatsappResponse,
                $userResolver
            );
        }

        if ($intentName === 'draft_session_update') {
            return $this->handleQuickSessionCommand(
                [
                    'action'   => 'update_qty',
                    'selector' => (string) ($parsedIntent['target_item'] ?? ''),
                    'qty'      => (float) ($parsedIntent['target_qty'] ?? 0),
                ],
                $activeSession,
                $pendingActions->get($this->senderPhone),
                $pendingActions,
                $draftSessions,
                $reportManager,
                $whatsappResponse,
                $userResolver
            );
        }

        if (!in_array($intentName, ['create_sale_draft', 'create_purchase_draft', 'create_draft_ambiguous'], true)) {
            return false;
        }

        $incomingType = match ($intentName) {
            'create_sale_draft'     => 'sale',
            'create_purchase_draft' => 'purchase',
            default                 => null,
        };

        $incomingParty = trim((string) (
            $parsedIntent['customer_name']
            ?? $parsedIntent['supplier_name']
            ?? $parsedIntent['party_name']
            ?? ''
        ));

        // حماية: منع خلط فاتورة طرف مختلف فوق الجلسة المفتوحة
        $existingParty = trim((string) ($activeSession['party_name'] ?? ''));
        if ($existingParty !== '' && $incomingParty !== '' && !$this->partiesRoughlyMatch($existingParty, $incomingParty)) {
            $openCount = count($activeSession['items'] ?? []);
            $whatsappResponse->sendTextMessage(
                $this->senderPhone,
                "⚠️ عندك مسودة مفتوحة هسه لـ *{$existingParty}* ({$openCount} صنف).\nرسّل *تأكيد* تحفظها أول، أو *إلغاء* عشان نبدأ فاتورة جديدة لـ *{$incomingParty}*.",
                $this->replyTo,
                $this->messageId
            );
            return true;
        }

        $incomingItems = is_array($parsedIntent['items'] ?? null) ? $parsedIntent['items'] : [];
        $mergedItems   = !empty($incomingItems)
            ? $draftSessions->mergeItems($activeSession['items'] ?? [], $incomingItems)
            : ($activeSession['items'] ?? []);

        $mergedSession = [
            'invoice_type'  => $activeSession['invoice_type'] ?: $incomingType,
            'party_id'      => $activeSession['party_id'] ?? null,
            'party_name'    => $existingParty !== '' ? $existingParty : ($incomingParty !== '' ? $incomingParty : null),
            'payment_type'  => $parsedIntent['payment_type'] ?? ($activeSession['payment_type'] ?? null),
            'currency_code' => $parsedIntent['currency_code'] ?? ($activeSession['currency_code'] ?? null),
            'input_source'  => (string) ($parsedIntent['_input_source'] ?? $activeSession['input_source'] ?? 'text'),
            'transcript'    => trim((string) ($parsedIntent['transcript'] ?? '')) !== ''
                ? trim((string) $parsedIntent['transcript'])
                : ($activeSession['transcript'] ?? null),
            'items'         => $mergedItems,
        ];

        $draftSessions->put($this->senderPhone, $mergedSession);
        $addedNote = !empty($incomingItems)
            ? '➕ زدت ' . count($incomingItems) . ' صنف على نفس المسودة (بقت ' . count($mergedItems) . ' صنف)'
            : null;

        $this->renderSessionDraft($mergedSession, $reportManager, $whatsappResponse, $userResolver, false, $addedNote);
        return true;
    }

    /**
     * تطبيق تصحيحات متعددة (حذف/استبدال/تعديل كمية + إضافة أصناف) من رسالة واحدة نصية أو صوتية.
     *
     * @param  array<string, mixed>  $parsedIntent
     * @param  array<string, mixed>  $activeSession
     */
    protected function applySessionEdits(
        array $parsedIntent,
        array $activeSession,
        PendingActionStoreService $pendingActions,
        WhatsAppDraftSessionService $draftSessions,
        ReportManagerService $reportManager,
        WhatsAppResponseService $whatsappResponse,
        WhatsAppUserResolverService $userResolver
    ): bool {
        $edits    = is_array($parsedIntent['edits'] ?? null) ? $parsedIntent['edits'] : [];
        $incoming = is_array($parsedIntent['items'] ?? null) ? $parsedIntent['items'] : [];
        $result   = $draftSessions->applyEdits($activeSession['items'] ?? [], $edits);
        $items    = $result['items'];
        $notes    = $result['notes'];

        if (!empty($incoming)) {
            $items   = $draftSessions->mergeItems($items, $incoming);
            $notes[] = 'زدت ' . count($incoming) . ' صنف';
        }

        if (empty($notes)) {
            $failedText = !empty($result['failed']) ? ' (' . implode('، ', $result['failed']) . ')' : '';
            $whatsappResponse->sendTextMessage(
                $this->senderPhone,
                "⚠️ ما قدرت أحدد الصنف الداير تعدّله{$failedText}.\nقول رقمه زي: `احذف 3` أو `بدّل 2 بـ [صنف]`، أو رسّل `ملخص` عشان تشوف الأرقام.",
                $this->replyTo,
                $this->messageId
            );
            return true;
        }

        if (empty($items)) {
            $pendingActions->forget($this->senderPhone);
            $draftSessions->forget($this->senderPhone);
            $whatsappResponse->sendTextMessage(
                $this->senderPhone,
                '🗑️ ' . implode(' · ', $notes) . "\nوالمسودة بقت فاضية فقفلتها.",
                $this->replyTo,
                $this->messageId
            );
            return true;
        }

        $activeSession['items'] = $items;
        if (!empty($parsedIntent['payment_type'])) {
            $activeSession['payment_type'] = (string) $parsedIntent['payment_type'];
        }
        $draftSessions->put($this->senderPhone, $activeSession);

        $prefix = '✏️ تمام، ' . implode(' · ', $notes);
        if (!empty($result['failed'])) {
            $prefix .= "\n⚠️ ما لقيت: " . implode('، ', $result['failed']);
        }

        $this->renderSessionDraft($activeSession, $reportManager, $whatsappResponse, $userResolver, false, $prefix);
        return true;
    }

    /**
     * إعادة بناء وعرض معاينة الجلسة المفتوحة من خلال المعالج المناسب لصلاحيات المستخدم.
     *
     * @param  array<string, mixed>  $session
     */
    protected function renderSessionDraft(
        array $session,
        ReportManagerService $reportManager,
        WhatsAppResponseService $whatsappResponse,
        WhatsAppUserResolverService $userResolver,
        bool $forceFullSummary = false,
        ?string $prefixNote = null
    ): void {
        $type       = $session['invoice_type'] ?? null;
        $intentName = match ($type) {
            'sale'     => 'create_sale_draft',
            'purchase' => 'create_purchase_draft',
            default    => 'create_draft_ambiguous',
        };

        $auth = $userResolver->authorizeIntent($this->senderPhone, $intentName);
        if (!$auth['allowed']) {
            $whatsappResponse->sendTextMessage(
                $this->senderPhone,
                (string) $auth['reason'],
                $this->replyTo,
                $this->messageId
            );
            return;
        }

        $payload = [
            'intent'                 => $intentName,
            'sender_phone'           => $this->senderPhone,
            'user'                   => $auth['user'],
            'customer_name'          => $type === 'sale' ? ($session['party_name'] ?? null) : null,
            'supplier_name'          => $type === 'purchase' ? ($session['party_name'] ?? null) : null,
            'party_name'             => $session['party_name'] ?? null,
            'payment_type'           => $session['payment_type'] ?? null,
            'currency_code'          => $session['currency_code'] ?? null,
            'items'                  => $session['items'] ?? [],
            'transcript'             => $session['transcript'] ?? null,
            '_input_source'          => $session['input_source'] ?? 'text',
            '_requires_confirmation' => true,
            '_force_full_summary'    => $forceFullSummary,
        ];

        $reply = $reportManager->generateReport($payload);
        if ($prefixNote !== null && $prefixNote !== '') {
            $reply = "{$prefixNote}\n" . $reply;
        }

        $whatsappResponse->sendTextMessage($this->senderPhone, $reply, $this->replyTo, $this->messageId);
    }

    protected function partiesRoughlyMatch(string $a, string $b): bool
    {
        $na = mb_strtolower(str_replace(['أ', 'إ', 'آ', 'ى', 'ة', ' '], ['ا', 'ا', 'ا', 'ي', 'ه', ''], trim($a)), 'UTF-8');
        $nb = mb_strtolower(str_replace(['أ', 'إ', 'آ', 'ى', 'ة', ' '], ['ا', 'ا', 'ا', 'ي', 'ه', ''], trim($b)), 'UTF-8');

        return $na === $nb || str_contains($na, $nb) || str_contains($nb, $na);
    }

    /**
     * تنزيل ملف الوسائط من رابط البوابة المؤقت لمرة واحدة وحفظه في مجلد النظام المؤقت.
     *
     * @param  array{download_url: string, category: string, mime_type: string, filename: string, size: int}  $media
     * @return array{path: string, category: string, mime_type: string, filename: string}|null
     */
    protected function downloadGatewayMedia(array $media): ?array
    {
        $tenantCode    = trim((string) config('services.whatsapp_client.tenant_code', ''));
        $gatewaySecret = (string) config('services.whatsapp_client.gateway_secret', '');

        if ($tenantCode === '' || $gatewaySecret === '') {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'X-Tenant-Code'    => $tenantCode,
                'X-Gateway-Secret' => $gatewaySecret,
            ])->timeout(15)->get($media['download_url']);

            if (!$response->successful()) {
                Log::warning('⚠️ [WA-Queue] فشل تنزيل الوسائط من البوابة المركزية', [
                    'status'     => $response->status(),
                    'message_id' => $this->messageId,
                ]);
                return null;
            }

            $bytes = $response->body();
            if ($bytes === '') {
                return null;
            }

            $ext      = strtolower(pathinfo($media['filename'], PATHINFO_EXTENSION));
            $safeExt  = ($ext !== '' && preg_match('/^[a-z0-9]{2,5}$/', $ext)) ? ".{$ext}" : '';
            $tempPath = tempnam(sys_get_temp_dir(), 'wa_media_');

            if ($tempPath === false) {
                return null;
            }

            if ($safeExt !== '') {
                $withExt = $tempPath . $safeExt;
                @rename($tempPath, $withExt);
                $tempPath = $withExt;
            }

            if (file_put_contents($tempPath, $bytes) === false) {
                @unlink($tempPath);
                return null;
            }

            return [
                'path'      => $tempPath,
                'category'  => $media['category'],
                'mime_type' => $media['mime_type'],
                'filename'  => $media['filename'],
            ];
        } catch (Throwable $e) {
            Log::warning('⚠️ [WA-Queue] استثناء أثناء تنزيل الوسائط من البوابة', [
                'message_id' => $this->messageId,
                'error'      => $e->getMessage(),
            ]);

            return null;
        }
    }
}