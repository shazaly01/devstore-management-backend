<?php

namespace App\Jobs;

use App\Services\WhatsApp\IntentParsingService;
use App\Services\WhatsApp\PendingActionStoreService;
use App\Services\WhatsApp\ReportManagerService;
use App\Services\WhatsApp\WhatsAppResponseService;
use App\Services\WhatsApp\WhatsAppUserResolverService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessWhatsAppMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * تحديد المحاولة بمرة واحدة فقط لمنع تكرار استهلاك التوكن ومنع إرسال رسائل مكررة للمدير
     *
     * @var int
     */
    public $tries = 1;

    /**
     * مهلة تنفيذ الوظيفة بالثواني (أقل من queue retry_after = 90 لمنع التكرار)
     *
     * @var int
     */
    public $timeout = 60;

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
        ?PendingActionStoreService $pendingActions = null
    ): void {
        $pendingActions ??= app(PendingActionStoreService::class);
        $tempFilePath     = null;

        try {
            // 0. التحقق المبكر من ردود التأكيد أو الإلغاء أو استكمال اسم العميل للعمليات المعلقة (0 توكن)
            if ($this->media === null) {
                $peekedPending = $pendingActions->get($this->senderPhone);
                if ($peekedPending !== null) {
                    if ($pendingActions->isCancelCommand($this->messageText)) {
                        $pendingActions->pull($this->senderPhone);
                        $whatsappResponse->sendTextMessage(
                            $this->senderPhone,
                            '❎ تم إلغاء المسودة المعلقة بنجاح. يمكنك إرسال طلب جديد في أي وقت.',
                            $this->replyTo,
                            $this->messageId
                        );
                        return;
                    }

                    $stage = (string) ($peekedPending['stage'] ?? 'confirm_draft');

                    if ($stage === 'awaiting_customer') {
                        if ($this->isStandardQueryOrHelp($this->messageText)) {
                            $pendingActions->forget($this->senderPhone);
                        } else {
                            $pending = $pendingActions->pull($this->senderPhone);
                            if ($pending !== null) {
                                $this->completeAwaitingCustomerDraft(
                                    $pending,
                                    $this->messageText,
                                    $reportManager,
                                    $whatsappResponse,
                                    $userResolver
                                );
                                return;
                            }
                        }
                    } elseif ($pendingActions->isConfirmCommand($this->messageText)) {
                        $pending = $pendingActions->pull($this->senderPhone);
                        if ($pending !== null) {
                            $this->executePendingAction($pending, $reportManager, $whatsappResponse, $userResolver);
                            return;
                        }
                    } else {
                        // أي طلب جديد يلغي الحالة المعلقة تلقائياً حتى لا يعلق المستخدم
                        $pendingActions->forget($this->senderPhone);
                    }
                }
            }

            // 1. فحص مبكر لهوية المرسل قبل تنزيل الوسائط أو استدعاء Gemini لمنع هدر الرصيد
            if ($this->media !== null) {
                $earlyUser = $userResolver->resolveByPhone($this->senderPhone);
                if ($earlyUser === null && $userResolver->hasAnyConfiguredPhones()) {
                    $whatsappResponse->sendTextMessage(
                        $this->senderPhone,
                        '⛔ رقم هاتفك غير مرتبط بحساب مستخدم في النظام. يرجى مراجعة الإدارة لإضافة رقمك في شاشة المستخدمين.',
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
                        '⚠️ تعذر تحميل الملف المرفق أو انتهت صلاحيته. يرجى إعادة الإرسال.',
                        $this->replyTo,
                        $this->messageId
                    );
                    return;
                }
                $tempFilePath = $localMedia['path'];
            }

            // 3. تحليل النية واستخراج المقاصد (المسار السريع أو DeepSeek / Hybrid / Gemini)
            $parsedIntent = $intentParser->parseIntent($this->messageText, $this->senderPhone, $localMedia);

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
                    "⚠️ لم أتمكن من قراءة محتوى المرفق بوضوح.\nيرجى إرسال صورة أوضح أو تسجيل صوتي أوضح، أو كتابة الطلب نصياً.",
                    $this->replyTo,
                    $this->messageId
                );
                return;
            }

            $parsedIntent['sender_phone'] = $this->senderPhone;
            $parsedIntent['raw_message']  = $this->messageText;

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

            // 5. استعلام قاعدة البيانات وتوليد التقرير أو المسودة المطلوبة عبر المعالج المسجل
            $reportResult = $reportManager->generateReport($parsedIntent);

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
                '⚠️ عذراً، تعذر إكمال الطلب حالياً بسبب عطل مؤقت في المعالجة. يرجى المحاولة لاحقاً.',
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
     * استكمال مسودة مستخرجة من مرفق بعد إرسال المستخدم لاسم العميل في رسالة منفصلة (0 توكن).
     *
     * @param  array<string, mixed>  $pending
     */
    protected function completeAwaitingCustomerDraft(
        array $pending,
        string $replyText,
        ReportManagerService $reportManager,
        WhatsAppResponseService $whatsappResponse,
        WhatsAppUserResolverService $userResolver
    ): void {
        $auth = $userResolver->authorizeIntent($this->senderPhone, 'create_sale_draft');
        if (!$auth['allowed']) {
            $whatsappResponse->sendTextMessage(
                $this->senderPhone,
                (string) $auth['reason'],
                $this->replyTo,
                $this->messageId
            );
            return;
        }

        $data         = is_array($pending['data'] ?? null) ? $pending['data'] : [];
        $parsedFollow = $this->extractCustomerAndPaymentFromReply($replyText, $data['payment_type'] ?? null);

        $payload = [
            'intent'                 => 'create_sale_draft',
            'sender_phone'           => $this->senderPhone,
            'raw_message'            => $replyText,
            'user'                   => $auth['user'],
            'customer_name'          => $parsedFollow['customer_name'],
            'payment_type'           => $parsedFollow['payment_type'],
            'items'                  => $data['items'] ?? [],
            'transcript'             => $data['transcript'] ?? null,
            '_input_source'          => $data['input_source'] ?? 'document',
            '_requires_confirmation' => true,
        ];

        $result = $reportManager->generateReport($payload);
        $whatsappResponse->sendTextMessage($this->senderPhone, $result, $this->replyTo, $this->messageId);
    }

    /**
     * استخلاص اسم العميل وطريقة الدفع الاختيارية من رد نصي قصير (مثل: "دي لصيدلية الشفاء آجل").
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

        // إزالة العبارات التمهيدية الشائعة أمام اسم العميل دون المساس بالأسماء التي تبدأ بحرف اللام (مثل لؤي)
        $clean = (string) preg_replace(
            '/^(?:(?:دي|هذه|هذي|هاي|الفاتورة|الطلبية|فاتورة|طلبية)\s+)*(?:(?:للعميل|لعميل|العميل|عميل|لـ)\s+|ل(?=(?:صيدلية|شركة|متجر|مركز|مستشفى|مكتبة|سوبرماركت|مؤسسة|محل)))/u',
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
            '/^(التعليمات|تعليمات|مساعدة|الأوامر|الاوامر|القائمة|help|menu|\?|؟|مبيعات\s+.+|مصروفات\s+.+|السيولة|الكاش|النواقص|ديون العملاء|مستحقات الموردين)$/iu',
            $trimmed
        );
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