<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Customer;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppCostCenterResolverService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use Illuminate\Support\Facades\Log;
use Throwable;

class TopDebtorsQueryHandler implements QueryHandlerInterface
{
    protected WhatsAppMessageFormatter $fmt;
    protected WhatsAppCostCenterResolverService $costCenters;

    public function __construct(
        ?WhatsAppMessageFormatter $fmt = null,
        ?WhatsAppCostCenterResolverService $costCenters = null
    ) {
        $this->fmt         = $fmt ?? app(WhatsAppMessageFormatter::class);
        $this->costCenters = $costCenters ?? app(WhatsAppCostCenterResolverService::class);
    }

    public function getIntentName(): string
    {
        return 'top_debtors';
    }

    public function getDescription(): string
    {
        return 'عرض أعلى 10 عملاء عليهم مديونيات مستحقة للشركة مرتبة من الأعلى إلى الأقل.';
    }

    public function handle(array $parsedIntent): string
    {
        $rawCenter = $parsedIntent['cost_center'] ?? $parsedIntent['branch'] ?? null;
        $resolved  = $this->costCenters->resolve(is_string($rawCenter) ? $rawCenter : null);

        if ($resolved['not_found'] && $resolved['query'] !== null) {
            return $this->costCenters->notFoundMessage($resolved['query']);
        }

        $scopedWarning = $resolved['cost_center'] !== null
            ? 'ملاحظة: مديونيات العملاء شاملة لكل الشركة (غير مقسمة بمركز تكلفة).'
            : null;

        try {
            $customers = Customer::query()
                ->whereNull('deleted_at')
                ->where('current_balance', '>', 0)
                ->orderByDesc('current_balance')
                ->take(10)
                ->get(['name', 'phone', 'current_balance']);

            if ($customers->isEmpty()) {
                return '✅ لا توجد مديونيات مسجلة على العملاء حالياً.';
            }

            $listLines = [];
            $totalDebt = 0.0;

            foreach ($customers as $index => $customer) {
                $balance    = (float) $customer->current_balance;
                $totalDebt += $balance;
                $details    = [$this->fmt->bold($this->fmt->money($balance))];
                if (!empty($customer->phone)) {
                    $details[] = "📞 {$customer->phone}";
                }

                $listLines[] = $this->fmt->numbered($index + 1, (string) $customer->name, $details);
            }

            $count = $customers->count();
            $title = match ($count) {
                1       => 'عميل مدين واحد',
                2       => 'عميلان مدينان',
                default => "أعلى {$count} عملاء مدينين",
            };

            return $this->fmt->card([
                $this->fmt->header('👥', $title),
                $this->fmt->itemList($listLines),
                '💰 ' . $this->fmt->bold('الإجمالي الموضح: ' . $this->fmt->money($totalDebt)),
                $scopedWarning !== null ? $this->fmt->italic($scopedWarning) : null,
            ]);
        } catch (Throwable $e) {
            Log::error('TopDebtorsQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج تقرير ديون العملاء حالياً، يرجى المحاولة لاحقاً.';
        }
    }
}
