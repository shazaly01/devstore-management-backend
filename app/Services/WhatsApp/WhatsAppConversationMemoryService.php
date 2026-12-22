<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Cache;

/**
 * ذاكرة قصيرة لآخر استعلام قرائي ناجح لكل رقم، لتمكين الأسئلة المتابِعة مثل "وأمس؟" أو "طيب فرع بحري".
 */
class WhatsAppConversationMemoryService
{
    public const TTL_SECONDS = 600; // 10 دقائق

    /**
     * النيات القرائية التي تُحفظ كسياق للمتابعة.
     *
     * @var array<int, string>
     */
    public const REMEMBERED_INTENTS = [
        'sales_report',
        'liquidity_summary',
        'expenses_summary',
        'top_creditors',
        'top_debtors',
        'party_balance',
        'item_stock',
        'rep_item_inquiry',
        'batch_report',
        'low_stock',
        'latest_invoice',
        'rep_customers',
        'rep_statement',
    ];

    /**
     * الحقول المسموح بحفظها من النية (بدون أي بيانات أو أرقام من التقرير نفسه).
     *
     * @var array<int, string>
     */
    protected const FIELDS = [
        'intent',
        'period',
        'date',
        'cost_center',
        'item_name',
        'party_name',
        'party_type',
        'rep_name',
        'rep_section',
        'batch_filter',
    ];

    /**
     * @param  array<string, mixed>  $parsedIntent
     */
    public function remember(string $senderPhone, array $parsedIntent): void
    {
        $intent = (string) ($parsedIntent['intent'] ?? '');
        if (!in_array($intent, self::REMEMBERED_INTENTS, true)) {
            return;
        }

        $snapshot = [];
        foreach (self::FIELDS as $field) {
            $value = $parsedIntent[$field] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                $snapshot[$field] = mb_substr(trim((string) $value), 0, 60);
            }
        }

        Cache::put($this->cacheKey($senderPhone), $snapshot, self::TTL_SECONDS);
    }

    /**
     * @return array<string, string>|null
     */
    public function get(string $senderPhone): ?array
    {
        $snapshot = Cache::get($this->cacheKey($senderPhone));

        return is_array($snapshot) && !empty($snapshot['intent']) ? $snapshot : null;
    }

    public function forget(string $senderPhone): void
    {
        Cache::forget($this->cacheKey($senderPhone));
    }

    /**
     * سطر سياق مضغوط يُضاف لرسالة المستخدم فقط (لا يمس الـ System Prompt الثابت).
     *
     * @param  array<string, string>  $snapshot
     */
    public function buildContextLine(array $snapshot): string
    {
        $pairs = [];
        foreach ($snapshot as $key => $value) {
            $clean   = str_replace([',', ']', '[', "\n"], ' ', (string) $value);
            $pairs[] = "{$key}={$clean}";
        }

        return '[LAST_QUERY: ' . implode(', ', $pairs) . ']';
    }

    protected function cacheKey(string $senderPhone): string
    {
        $digits = (string) preg_replace('/[^0-9]/', '', $senderPhone);

        return 'wa_last_query:' . ($digits !== '' ? $digits : md5($senderPhone));
    }
}
