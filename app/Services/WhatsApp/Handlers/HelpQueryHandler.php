<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Setting;
use App\Models\User;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppCostCenterResolverService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use App\Services\WhatsApp\WhatsAppPersonaService;
use App\Services\WhatsApp\WhatsAppUserResolverService;

class HelpQueryHandler implements QueryHandlerInterface
{
    protected WhatsAppMessageFormatter $fmt;
    protected WhatsAppCostCenterResolverService $costCenters;

    public function __construct(
        protected WhatsAppUserResolverService $userResolver,
        ?WhatsAppMessageFormatter $fmt = null,
        ?WhatsAppCostCenterResolverService $costCenters = null
    ) {
        $this->fmt         = $fmt ?? app(WhatsAppMessageFormatter::class);
        $this->costCenters = $costCenters ?? app(WhatsAppCostCenterResolverService::class);
    }

    public function getIntentName(): string
    {
        return 'help_menu';
    }

    public function getDescription(): string
    {
        return 'عرض دليل الأوامر السريعة المخصصة حسب صلاحيات المستخدم.';
    }

    public function handle(array $parsedIntent): string
    {
        /** @var User|null $user */
        $user = $parsedIntent['user'] ?? null;

        $greeting = $user !== null
            ? app(WhatsAppPersonaService::class)->timeGreeting($user) . ' — دي الحاجات البتقدر تطلبها:'
            : 'اكتب طلبك طوالي بأي صيغة من دي:';

        $batchesEnabled  = (bool) Setting::get('inventory_enable_batches', false);
        $repsEnabled     = (bool) Setting::get('sales_enable_representatives', false);
        $hasCostCenters  = $this->costCenters->hasCostCenters();
        $isRestrictedRep = $this->userResolver->isRestrictedToOwnRepresentative($user);
        $canManageReps   = $this->userResolver->canManageAllRepresentatives($user);

        $sections = [$this->fmt->header('📋', 'الأوامر السريعة', $greeting)];

        // 1. إنشاء المسودات
        $canSaleDraft     = $this->userResolver->canHandleIntent($user, 'create_sale_draft');
        $canPurchaseDraft = $this->userResolver->canHandleIntent($user, 'create_purchase_draft');
        if ($canSaleDraft || $canPurchaseDraft) {
            $aiMode        = strtolower(trim((string) config('services.whatsapp_ai.mode', 'deepseek')));
            $geminiEnabled = in_array($aiMode, ['hybrid', 'gemini'], true) && trim((string) config('services.gemini.key', '')) !== '';
            $lines         = ['🧾 ' . $this->fmt->bold('إنشاء مسودة فاتورة')];

            if ($canSaleDraft) {
                $lines[] = '• ' . $this->fmt->code('فاتورة مبيعات [عميل]: 10 [صنف] آجل');
            }
            if ($canPurchaseDraft) {
                $lines[] = '• ' . $this->fmt->code('فاتورة مشتريات من [مورد]: 20 [صنف]');
            }
            $lines[] = $geminiEnabled
                ? '• يدعم رسالة صوتية وصورة وPDF / Word / Excel'
                : '• يدعم ملفات Word (.docx) و Excel (.xlsx)';

            $sections[] = implode("\n", $lines);
        }

        // 2. التقارير المالية
        $financeLines = [];
        if ($this->userResolver->canHandleIntent($user, 'sales_report')) {
            $example        = $hasCostCenters ? ' · ' . $this->fmt->code('مبيعات فرع [الاسم]') : '';
            $financeLines[] = '• ' . $this->fmt->code('مبيعات اليوم') . ' · ' . $this->fmt->code('مبيعات الشهر') . $example;
        }
        if ($this->userResolver->canHandleIntent($user, 'liquidity_summary')) {
            $financeLines[] = '• ' . $this->fmt->code('السيولة') . ' · ' . $this->fmt->code('الكاش');
        }
        if ($this->userResolver->canHandleIntent($user, 'expenses_summary')) {
            $financeLines[] = '• ' . $this->fmt->code('مصروفات اليوم') . ' · ' . $this->fmt->code('مصروفات الشهر');
        }
        if (!empty($financeLines)) {
            $sections[] = implode("\n", array_merge(['📊 ' . $this->fmt->bold('المالية')], $financeLines));
        }

        // 3. المناديب
        if ($repsEnabled && ($isRestrictedRep || $this->userResolver->canHandleIntent($user, 'rep_customers') || $this->userResolver->canHandleIntent($user, 'rep_statement'))) {
            if ($isRestrictedRep || ($user !== null && !empty($user->sales_representative_id))) {
                $sections[] = implode("\n", [
                    '💼 ' . $this->fmt->bold('خدمات المندوب'),
                    '• ' . $this->fmt->code('صيدلياتي') . ' · ' . $this->fmt->code('رصيد [صيدلية]'),
                    '• ' . $this->fmt->code('عمولاتي') . ' · ' . $this->fmt->code('كشف حسابي'),
                ]);
            } elseif ($canManageReps) {
                $sections[] = implode("\n", [
                    '💼 ' . $this->fmt->bold('تقارير مناديب المبيعات'),
                    '• ' . $this->fmt->code('تقرير المناديب') . ' · ' . $this->fmt->code('صيدليات المناديب'),
                    '• ' . $this->fmt->code('كشف حساب المندوب [الاسم]'),
                ]);
            }
        }

        // 4. المخزون والصلاحيات والأصناف
        $stockLines = [];
        if ($this->userResolver->canHandleIntent($user, 'rep_item_inquiry') || $this->userResolver->canHandleIntent($user, 'item_stock')) {
            $stockLines[] = '• ' . $this->fmt->code('سعر وتوفر [صنف]') . ' · ' . $this->fmt->code('رصيد [صنف]');
        }
        if ($batchesEnabled && $this->userResolver->canHandleIntent($user, 'batch_report')) {
            $stockLines[] = '• ' . $this->fmt->code('باتشات [اسم الصنف]') . ' · ' . $this->fmt->code('باتش [رقم]');
            if (!$isRestrictedRep) {
                $stockLines[] = '• ' . $this->fmt->code('تقرير الصلاحيات') . ' · ' . $this->fmt->code('القريبة من الانتهاء');
            }
        }
        if ($this->userResolver->canHandleIntent($user, 'low_stock')) {
            $stockLines[] = '• ' . $this->fmt->code('النواقص');
        }
        if ($this->userResolver->canHandleIntent($user, 'create_item_draft')) {
            $stockLines[] = '• ' . $this->fmt->code('صنف جديد: [الاسم]، البيع [..]');
        }
        if (!empty($stockLines)) {
            $sections[] = implode("\n", array_merge(['📦 ' . $this->fmt->bold('المخزون والأصناف')], $stockLines));
        }

        // 5. الحسابات والديون
        if (!$isRestrictedRep) {
            $partyLines = [];
            if ($this->userResolver->canHandleIntent($user, 'top_debtors')) {
                $partyLines[] = '• ' . $this->fmt->code('ديون العملاء') . ' · ' . $this->fmt->code('مستحقات الموردين');
            }
            if ($this->userResolver->canHandleIntent($user, 'party_balance')) {
                $partyLines[] = '• ' . $this->fmt->code('رصيد [عميل أو مورد]');
            }
            if ($this->userResolver->canHandleIntent($user, 'latest_invoice')) {
                $partyLines[] = '• ' . $this->fmt->code('آخر فاتورة لعميل [الاسم]');
            }
            if (!empty($partyLines)) {
                $sections[] = implode("\n", array_merge(['👥 ' . $this->fmt->bold('الحسابات والديون')], $partyLines));
            }
        }

        $sections[] = $this->fmt->italic('اكتب طلبك بطريقتك العادية وأنا برد عليك طوالي.');

        return $this->fmt->card($sections);
    }

    /**
     * أمثلة قصيرة (حتى 3) مناسبة لصلاحيات المستخدم للتحية الأولى ورد عدم الفهم.
     *
     * @return array<int, string>
     */
    public function compactExamples(?User $user): array
    {
        $isRestrictedRep = $this->userResolver->isRestrictedToOwnRepresentative($user);
        $repsEnabled     = (bool) Setting::get('sales_enable_representatives', false);
        $candidates      = [];

        if ($repsEnabled && ($isRestrictedRep || ($user !== null && !empty($user->sales_representative_id)))) {
            $candidates[] = 'صيدلياتي';
        }
        if ($this->userResolver->canHandleIntent($user, 'sales_report')) {
            $candidates[] = 'مبيعات اليوم';
        }
        if ($this->userResolver->canHandleIntent($user, 'liquidity_summary')) {
            $candidates[] = 'السيولة';
        }
        if ($this->userResolver->canHandleIntent($user, 'rep_item_inquiry') || $this->userResolver->canHandleIntent($user, 'item_stock')) {
            $candidates[] = 'سعر وتوفر [صنف]';
        }
        if ($this->userResolver->canHandleIntent($user, 'create_sale_draft')) {
            $candidates[] = 'فاتورة مبيعات [عميل]: 10 [صنف]';
        }
        if (!$isRestrictedRep && $this->userResolver->canHandleIntent($user, 'party_balance')) {
            $candidates[] = 'رصيد [عميل]';
        }

        return array_map(
            fn (string $example) => $this->fmt->code($example),
            array_slice(array_values(array_unique($candidates)), 0, 3)
        );
    }
}
