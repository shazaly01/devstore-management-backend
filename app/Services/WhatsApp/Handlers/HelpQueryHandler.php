<?php

namespace App\Services\WhatsApp\Handlers;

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

        if ($this->userResolver->canHandleIntent($user, 'create_sale_draft')) {
            $aiMode        = strtolower(trim((string) config('services.whatsapp_ai.mode', 'deepseek')));
            $geminiEnabled = in_array($aiMode, ['hybrid', 'gemini'], true) && trim((string) config('services.gemini.key', '')) !== '';

            $output .= "🧾 *{$sectionNumber}. إنشاء مسودة فاتورة مبيعات:*\n";
            $output .= "• `فاتورة مبدئية [اسم العميل] آجل: 10 بنادول، 5 أوجمنتين`\n";
            $output .= "• `طلبية صيدلية الشفاء كاش: 3 شريط أموكسيل`\n";
            if ($geminiEnabled) {
                $output .= "• 🎙️ كما يمكنك إرسال *رسالة صوتية* أو *صورة طلبية* أو ملف *PDF / Word / Excel* لإنشاء المسودة تلقائياً.\n\n";
            } else {
                $output .= "• 📑 كما يمكنك إرسال ملف *Word (.docx)* أو *Excel (.xlsx)* لإنشاء المسودة تلقائياً.\n\n";
            }
            $sectionNumber++;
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

        if (
            $this->userResolver->canHandleIntent($user, 'rep_item_inquiry')
            || $this->userResolver->canHandleIntent($user, 'item_stock')
        ) {
            $output .= "📦 *{$sectionNumber}. المخزون والأسعار والنواقص:*\n";
            $output .= "• `سعر وتوفر [اسم الصنف]` (مثال: `توفر بنادول`)\n";
            if ($this->userResolver->canHandleIntent($user, 'low_stock')) {
                $output .= "• `النواقص` (الأصناف القريبة من النفاد)\n";
            }
            $output .= "\n";
            $sectionNumber++;
        }

        if (
            $this->userResolver->canHandleIntent($user, 'top_debtors')
            || $this->userResolver->canHandleIntent($user, 'party_balance')
            || $this->userResolver->canHandleIntent($user, 'latest_invoice')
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
