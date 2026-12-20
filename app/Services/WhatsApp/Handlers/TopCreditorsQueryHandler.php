<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Supplier;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppCostCenterResolverService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use Illuminate\Support\Facades\Log;
use Throwable;

class TopCreditorsQueryHandler implements QueryHandlerInterface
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
        return 'top_creditors';
    }

    public function getDescription(): string
    {
        return 'عرض أعلى 10 موردين لهم مستحقات مالية على الشركة مرتبة من الأعلى إلى الأقل.';
    }

    public function handle(array $parsedIntent): string
    {
        $rawCenter = $parsedIntent['cost_center'] ?? $parsedIntent['branch'] ?? null;
        $resolved  = $this->costCenters->resolve(is_string($rawCenter) ? $rawCenter : null);

        if ($resolved['not_found'] && $resolved['query'] !== null) {
            return $this->costCenters->notFoundMessage($resolved['query']);
        }

        $scopedWarning = $resolved['cost_center'] !== null
            ? 'ملاحظة: مستحقات الموردين شاملة لكل الشركة (غير مقسمة بمركز تكلفة).'
            : null;

        try {
            $suppliers = Supplier::query()
                ->whereNull('deleted_at')
                ->where('current_balance', '>', 0)
                ->orderByDesc('current_balance')
                ->take(10)
                ->get(['name', 'phone', 'current_balance']);

            if ($suppliers->isEmpty()) {
                return '✅ لا توجد مستحقات مسجلة للموردين حالياً.';
            }

            $listLines = [];
            $totalDebt = 0.0;

            foreach ($suppliers as $index => $supplier) {
                $balance    = (float) $supplier->current_balance;
                $totalDebt += $balance;
                $details    = [$this->fmt->bold($this->fmt->money($balance))];
                if (!empty($supplier->phone)) {
                    $details[] = "📞 {$supplier->phone}";
                }

                $listLines[] = $this->fmt->numbered($index + 1, (string) $supplier->name, $details);
            }

            $count = $suppliers->count();
            $title = match ($count) {
                1       => 'مورد دائن واحد',
                2       => 'موردان دائنان',
                default => "أعلى {$count} موردين دائنين",
            };

            return $this->fmt->card([
                $this->fmt->header('📋', $title),
                $this->fmt->itemList($listLines),
                '💰 ' . $this->fmt->bold('الإجمالي الموضح: ' . $this->fmt->money($totalDebt)),
                $scopedWarning !== null ? $this->fmt->italic($scopedWarning) : null,
            ]);
        } catch (Throwable $e) {
            Log::error('TopCreditorsQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج تقرير مستحقات الموردين حالياً، يرجى المحاولة لاحقاً.';
        }
    }
}
