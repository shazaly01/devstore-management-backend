<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Bank;
use App\Models\Treasury;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\WhatsAppCostCenterResolverService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use Illuminate\Support\Facades\Log;
use Throwable;

class LiquidityQueryHandler implements QueryHandlerInterface
{
    protected const MAX_ACCOUNTS = 12;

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
        return 'liquidity_summary';
    }

    public function getDescription(): string
    {
        return 'استعلام عن الموقف المالي والسيولة النقدية المتاحة وأرصدة الخزائن والبنوك.';
    }

    public function handle(array $parsedIntent): string
    {
        $rawCenter = $parsedIntent['cost_center'] ?? $parsedIntent['branch'] ?? null;
        $resolved  = $this->costCenters->resolve(is_string($rawCenter) ? $rawCenter : null);

        if ($resolved['not_found'] && $resolved['query'] !== null) {
            return $this->costCenters->notFoundMessage($resolved['query']);
        }

        $scopedWarning = $resolved['cost_center'] !== null
            ? "ملاحظة: أرصدة الخزائن والبنوك شاملة لكل الشركة (غير مقسمة بمركز تكلفة)."
            : null;

        try {
            $treasuries = Treasury::query()
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderByDesc('current_balance')
                ->get(['name', 'current_balance']);

            $banks = Bank::query()
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderByDesc('current_balance')
                ->get(['name', 'current_balance']);

            $totalTreasury = (float) $treasuries->sum('current_balance');
            $totalBank     = (float) $banks->sum('current_balance');
            $grandTotal    = $totalTreasury + $totalBank;

            $treasuryLines = ['💵 ' . $this->fmt->bold('الخزائن: ' . $this->fmt->money($totalTreasury))];
            if ($treasuries->isEmpty()) {
                $treasuryLines[] = 'ما في خزائن نشطة.';
            } else {
                foreach ($treasuries->take(self::MAX_ACCOUNTS) as $t) {
                    $treasuryLines[] = "• {$t->name}: " . $this->fmt->money((float) $t->current_balance);
                }
                $hidden = $treasuries->count() - self::MAX_ACCOUNTS;
                if ($hidden > 0) {
                    $otherSum        = (float) $treasuries->slice(self::MAX_ACCOUNTS)->sum('current_balance');
                    $treasuryLines[] = "• أخرى ({$hidden}): " . $this->fmt->money($otherSum);
                }
            }

            $bankLines = ['🏦 ' . $this->fmt->bold('البنوك: ' . $this->fmt->money($totalBank))];
            if ($banks->isEmpty()) {
                $bankLines[] = 'ما في حسابات بنكية نشطة.';
            } else {
                foreach ($banks->take(self::MAX_ACCOUNTS) as $b) {
                    $bankLines[] = "• {$b->name}: " . $this->fmt->money((float) $b->current_balance);
                }
                $hidden = $banks->count() - self::MAX_ACCOUNTS;
                if ($hidden > 0) {
                    $otherSum    = (float) $banks->slice(self::MAX_ACCOUNTS)->sum('current_balance');
                    $bankLines[] = "• أخرى ({$hidden}): " . $this->fmt->money($otherSum);
                }
            }

            // الجواب أولاً: إجمالي السيولة في أول سطر ثم التفاصيل
            return $this->fmt->card([
                $this->fmt->header('💰', 'موقف السيولة النقدية', $this->fmt->friendlyDate(now())),
                'السيولة كلها ' . $this->fmt->bold($this->fmt->money($grandTotal)),
                implode("\n", $treasuryLines),
                implode("\n", $bankLines),
                $scopedWarning !== null ? $this->fmt->italic($scopedWarning) : null,
            ]);
        } catch (Throwable $e) {
            Log::error('LiquidityQueryHandler Error: ' . $e->getMessage());

            return '⚠️ تعذر استخراج تقرير السيولة النقدية حالياً، يرجى المحاولة لاحقاً.';
        }
    }
}
