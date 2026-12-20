<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Setting;
use App\Models\User;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppUserResolverService;

class HelpQueryHandler implements QueryHandlerInterface
{
    public function __construct(
        protected WhatsAppUserResolverService $userResolver
    ) {}

    public function getIntentName(): string
    {
        return 'help_menu';
    }

    public function getDescription(): string
    {
        return 'عرض دليل الاستعلامات والأوامر السريعة المخصصة حسب صلاحيات المستخدم.';
    }

    public function handle(array $parsedIntent): string
    {
        /** @var User|null $user */
        $user = $parsedIntent['user'] ?? null;

        $greeting = $user !== null
            ? "مرحباً *{$user->full_name}*! الأوامر المتاحة لصلاحياتك:"
            : 'مرحباً بك! يمكنك الاستعلام مباشرة بكتابة أي جملة من الجمل التالية:';

        $output  = "📋 *دليل الأوامر والاستعلامات السريعة*\n";
        $output .= "-----------------------------------\n";
        $output .= "{$greeting}\n\n";

        $sectionNumber = 1;
        $batchesEnabled = (bool) Setting::get('inventory_enable_batches', false);
        $repsEnabled = (bool) Setting::get('sales_enable_representatives', false);
        $isRestrictedRep = $this->userResolver->isRestrictedToOwnRepresentative($user);
        $canManageReps = $this->userResolver->canManageAllRepresentatives($user);

        $canSaleDraft     = $this->userResolver->canHandleIntent($user, 'create_sale_draft');
        $canPurchaseDraft = $this->userResolver->canHandleIntent($user, 'create_purchase_draft');

        if ($canSaleDraft || $canPurchaseDraft) {
            $aiMode        = strtolower(trim((string) config('services.whatsapp_ai.mode', 'deepseek')));
            $geminiEnabled = in_array($aiMode, ['hybrid', 'gemini'], true) && trim((string) config('services.gemini.key', '')) !== '';

            $title = ($canSaleDraft && $canPurchaseDraft)
                ? 'إنشاء مسودة فاتورة (مبيعات / مشتريات):'
                : ($canSaleDraft ? 'إنشاء مسودة فاتورة مبيعات:' : 'إنشاء مسودة فاتورة مشتريات:');

            $output .= "🧾 *{$sectionNumber}. {$title}*\n";
            if ($canSaleDraft) {
                $output .= "• `فاتورة مبيعات [اسم العميل] آجل: 10 [الصنف 1]، 5 [الصنف 2]`\n";
            }
            if ($canPurchaseDraft) {
                $output .= "• `فاتورة مشتريات من [اسم المورد] آجل: 20 [اسم الصنف]`\n";
            }
            if ($geminiEnabled) {
                $output .= "• 🎙️ كما يمكنك إرسال *رسالة صوتية* أو *صورة فاتورة* أو ملف *PDF / Word / Excel* لإنشاء المسودة تلقائياً.\n\n";
            } else {
                $output .= "• 📑 كما يمكنك إرسال ملف *Word (.docx)* أو *Excel (.xlsx)* لإنشاء المسودة تلقائياً.\n\n";
            }
            $sectionNumber++;
        }

        if ($repsEnabled && ($isRestrictedRep || $this->userResolver->canHandleIntent($user, 'rep_customers') || $this->userResolver->canHandleIntent($user, 'rep_statement'))) {
            if ($isRestrictedRep || ($user !== null && !empty($user->sales_representative_id))) {
                $output .= "💼 *{$sectionNumber}. خدمات المندوب (صيدلياتي وعمولاتي):*\n";
                $output .= "• `صيدلياتي` أو `مديونيات صيدلياتي`\n";
                $output .= "• `رصيد [اسم الصيدلية]` أو `آخر فاتورة لعميل [اسم الصيدلية]`\n";
                $output .= "• `نسبتي` أو `مستحقاتي` أو `عمولاتي الشهر الماضي`\n";
                $output .= "• `كشف حسابي` أو `كشف حسابي الشامل`\n\n";
                $sectionNumber++;
            } elseif ($canManageReps) {
                $output .= "💼 *{$sectionNumber}. تقارير مناديب المبيعات:*\n";
                $output .= "• `تقرير المناديب` أو `صيدليات المناديب`\n";
                $output .= "• `صيدليات المندوب [الاسم]` أو `مستحقات المندوب [الاسم]`\n";
                $output .= "• `كشف حساب المندوب [الاسم]`\n\n";
                $sectionNumber++;
            }
        }

        if ($this->userResolver->canHandleIntent($user, 'liquidity_summary')) {
            $output .= "💵 *{$sectionNumber}. الكاش والسيولة (الخزائن والبنوك):*\n";
            $output .= "• `الكاش` أو `السيولة`\n";
            $output .= "• `رصيد الخزينة` أو `رصيد البنك`\n\n";
            $sectionNumber++;
        }

        if ($this->userResolver->canHandleIntent($user, 'sales_report')) {
            $output .= "📊 *{$sectionNumber}. المبيعات:*\n";
            $output .= "• `مبيعات اليوم` أو `مبيعات أمس`\n";
            $output .= "• `مبيعات هذا الأسبوع` أو `مبيعات هذا الشهر`\n\n";
            $sectionNumber++;
        }

        if ($this->userResolver->canHandleIntent($user, 'expenses_summary')) {
            $output .= "💸 *{$sectionNumber}. المصروفات:*\n";
            $output .= "• `مصروفات اليوم` أو `مصروفات أمس`\n";
            $output .= "• `مصروفات هذا الشهر`\n\n";
            $sectionNumber++;
        }

        if ($this->userResolver->canHandleIntent($user, 'create_item_draft')) {
            $output .= "🆕 *{$sectionNumber}. إضافة صنف جديد للدليل:*\n";
            $output .= "• أرسل صورة واضحة لعبوة الصنف أو اكتب: `صنف جديد: [الاسم]، تصنيف [التصنيف]، [الوحدة]، التكلفة [..]، البيع [..]`\n\n";
            $sectionNumber++;
        }

        if (
            $this->userResolver->canHandleIntent($user, 'rep_item_inquiry')
            || $this->userResolver->canHandleIntent($user, 'item_stock')
            || ($batchesEnabled && $this->userResolver->canHandleIntent($user, 'batch_report'))
        ) {
            $output .= "📦 *{$sectionNumber}. المخزون والأسعار والنواقص:*\n";
            $output .= "• `سعر وتوفر [اسم الصنف]` أو `رصيد [اسم الصنف]`\n";
            if ($batchesEnabled && $this->userResolver->canHandleIntent($user, 'batch_report')) {
                $output .= "• `باتشات [اسم الصنف]` أو `باتش [رقم التشغيلة]`\n";
                if (!$isRestrictedRep) {
                    $output .= "• `تقرير الصلاحيات` أو `الباتشات المنتهية` أو `القريبة من الانتهاء`\n";
                }
            }
            if ($this->userResolver->canHandleIntent($user, 'low_stock')) {
                $output .= "• `النواقص` (الأصناف القريبة من النفاد)\n";
            }
            $output .= "\n";
            $sectionNumber++;
        }

        if (
            !$isRestrictedRep
            && (
                $this->userResolver->canHandleIntent($user, 'top_debtors')
                || $this->userResolver->canHandleIntent($user, 'party_balance')
                || $this->userResolver->canHandleIntent($user, 'latest_invoice')
            )
        ) {
            $output .= "👥 *{$sectionNumber}. الحسابات والديون:*\n";
            if ($this->userResolver->canHandleIntent($user, 'top_debtors')) {
                $output .= "• `ديون العملاء` أو `مستحقات الموردين`\n";
            }
            if ($this->userResolver->canHandleIntent($user, 'party_balance')) {
                $output .= "• `رصيد [اسم العميل أو المورد]`\n";
            }
            if ($this->userResolver->canHandleIntent($user, 'latest_invoice')) {
                $output .= "• `آخر فاتورة لعميل [الاسم]`\n";
            }
            $output .= "\n";
        }

        $output .= "-----------------------------------\n";
        $output .= "💡 *ملاحظة*: اكتب طلبك بصيغتك المعتادة وسأرد عليك فوراً.";

        return trim($output);
    }
}
