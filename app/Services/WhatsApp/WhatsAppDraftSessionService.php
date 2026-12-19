<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Cache;

class WhatsAppDraftSessionService
{
    public const TTL_SECONDS = 900; // 15 دقيقة تتجدد مع كل تفاعل

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $senderPhone): ?array
    {
        $session = Cache::get($this->cacheKey($senderPhone));

        return is_array($session) && !empty($session['items']) ? $session : null;
    }

    /**
     * @param  array<string, mixed>  $session
     */
    public function put(string $senderPhone, array $session): void
    {
        $session['updated_at'] = time();
        Cache::put($this->cacheKey($senderPhone), $session, self::TTL_SECONDS);
    }

    public function forget(string $senderPhone): void
    {
        Cache::forget($this->cacheKey($senderPhone));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function pull(string $senderPhone): ?array
    {
        $session = Cache::pull($this->cacheKey($senderPhone));

        return is_array($session) ? $session : null;
    }

    /**
     * دمج أصناف جديدة فوق أصناف الجلسة الحالية (جمع الكميات للأصناف المتطابقة بالاسم والوحدة).
     *
     * @param  array<int, array<string, mixed>>  $existing
     * @param  array<int, array<string, mixed>>  $incoming
     * @return array<int, array<string, mixed>>
     */
    public function mergeItems(array $existing, array $incoming): array
    {
        $merged = array_values($existing);

        foreach ($incoming as $newRow) {
            if (!is_array($newRow)) {
                continue;
            }

            $name = trim((string) ($newRow['name'] ?? ''));
            $qty  = (float) ($newRow['qty'] ?? $newRow['quantity'] ?? 0);
            if ($name === '' || $qty <= 0) {
                continue;
            }

            $unit     = trim((string) ($newRow['unit'] ?? ''));
            $newKey   = $this->itemKey($name, $unit);
            $matched  = false;

            foreach ($merged as $idx => $oldRow) {
                $oldKey = $this->itemKey(
                    (string) ($oldRow['name'] ?? ''),
                    (string) ($oldRow['unit'] ?? '')
                );

                if ($oldKey === $newKey) {
                    $merged[$idx]['qty'] = round((float) ($oldRow['qty'] ?? $oldRow['quantity'] ?? 0) + $qty, 4);
                    if (!empty($newRow['alt_name']) && empty($oldRow['alt_name'])) {
                        $merged[$idx]['alt_name'] = $newRow['alt_name'];
                    }
                    if (!empty($newRow['unit_cost'])) {
                        $merged[$idx]['unit_cost'] = $newRow['unit_cost'];
                    }
                    if (!empty($newRow['batch_number'])) {
                        $merged[$idx]['batch_number'] = $newRow['batch_number'];
                    }
                    if (!empty($newRow['expiry_date'])) {
                        $merged[$idx]['expiry_date'] = $newRow['expiry_date'];
                    }
                    $matched = true;
                    break;
                }
            }

            if (!$matched) {
                $merged[] = array_merge($newRow, [
                    'name' => $name,
                    'qty'  => $qty,
                ]);
            }
        }

        return $merged;
    }

    /**
     * حذف صنف من الجلسة برقم السطر (مثل 3) أو باسمه (مثل بنادول).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{items: array<int, array<string, mixed>>, removed: ?string}
     */
    public function removeItem(array $items, string $selector): array
    {
        $items    = array_values($items);
        $selector = trim($selector);

        if ($selector === '' || empty($items)) {
            return ['items' => $items, 'removed' => null];
        }

        if (ctype_digit($selector)) {
            $idx = (int) $selector - 1;
            if (isset($items[$idx])) {
                $removedName = (string) ($items[$idx]['name'] ?? "سطر {$selector}");
                array_splice($items, $idx, 1);

                return ['items' => array_values($items), 'removed' => $removedName];
            }

            return ['items' => $items, 'removed' => null];
        }

        $needle = $this->normalizeBasic($selector);
        foreach ($items as $idx => $row) {
            $haystack = $this->normalizeBasic((string) ($row['name'] ?? ''));
            $altHay   = $this->normalizeBasic((string) ($row['alt_name'] ?? ''));

            if ($haystack !== '' && (str_contains($haystack, $needle) || str_contains($needle, $haystack))) {
                $removedName = (string) ($row['name'] ?? $selector);
                array_splice($items, $idx, 1);

                return ['items' => array_values($items), 'removed' => $removedName];
            }

            if ($altHay !== '' && (str_contains($altHay, $needle) || str_contains($needle, $altHay))) {
                $removedName = (string) ($row['name'] ?? $selector);
                array_splice($items, $idx, 1);

                return ['items' => array_values($items), 'removed' => $removedName];
            }
        }

        return ['items' => $items, 'removed' => null];
    }

    /**
     * تعديل كمية صنف داخل الجلسة برقم السطر أو باسمه.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{items: array<int, array<string, mixed>>, updated: ?string}
     */
    public function updateItemQty(array $items, string $selector, float $qty): array
    {
        $items    = array_values($items);
        $selector = trim($selector);

        if ($selector === '' || $qty <= 0 || empty($items)) {
            return ['items' => $items, 'updated' => null];
        }

        if (ctype_digit($selector)) {
            $idx = (int) $selector - 1;
            if (isset($items[$idx])) {
                $items[$idx]['qty'] = round($qty, 4);

                return ['items' => $items, 'updated' => (string) ($items[$idx]['name'] ?? "سطر {$selector}")];
            }

            return ['items' => $items, 'updated' => null];
        }

        $needle = $this->normalizeBasic($selector);
        foreach ($items as $idx => $row) {
            $haystack = $this->normalizeBasic((string) ($row['name'] ?? ''));
            if ($haystack !== '' && (str_contains($haystack, $needle) || str_contains($needle, $haystack))) {
                $items[$idx]['qty'] = round($qty, 4);

                return ['items' => $items, 'updated' => (string) ($row['name'] ?? $selector)];
            }
        }

        return ['items' => $items, 'updated' => null];
    }

    /**
     * سطر سياق مضغوط يُضاف لرسالة المستخدم فقط للحفاظ على Prompt Caching.
     *
     * @param  array<string, mixed>  $session
     */
    public function buildContextLine(array $session): string
    {
        $type = match ($session['invoice_type'] ?? null) {
            'sale'     => 'sale',
            'purchase' => 'purchase',
            default    => 'unspecified',
        };
        $party = trim((string) ($session['party_name'] ?? 'none'));
        $count = count($session['items'] ?? []);

        return "[OPEN_DRAFT_SESSION: type={$type}, party={$party}, items_count={$count}]";
    }

    /**
     * فحص أوامر الجلسة السريعة (0 توكن) قبل استدعاء الذكاء الاصطناعي.
     *
     * @return array<string, mixed>|null
     */
    public function parseQuickSessionCommand(string $text): ?array
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($clean === '') {
            return null;
        }

        if (preg_match('/^(تأكيد|تاكيد|نعم|موافق|اعتماد|اعتمد|حفظ|احفظ|تم|انتهيت|خلاص|yes|ok|confirm|save)$/iu', $clean)) {
            return ['action' => 'confirm'];
        }

        if (preg_match('/^(إلغاء|الغاء|تراجع|لا|كنسل|cancel|no)$/iu', $clean)) {
            return ['action' => 'cancel'];
        }

        if (preg_match('/^(ملخص|عرض|الفاتورة|السلة|الاصناف|الأصناف|summary|show)$/iu', $clean)) {
            return ['action' => 'summary'];
        }

        if (preg_match('/^(?:احذف|حذف|ازالة|إزالة|شيل|الغي\s+صنف|remove|delete)\s+(.+)$/iu', $clean, $m)) {
            return ['action' => 'remove', 'selector' => trim($m[1])];
        }

        if (preg_match('/^(?:عدل|عدّل|تعديل|غير|غيّر|كمية)\s+(.+?)\s+(?:لـ|ل|الى|إلى|=)\s*(\d+(?:\.\d+)?)$/iu', $clean, $m)) {
            return ['action' => 'update_qty', 'selector' => trim($m[1]), 'qty' => (float) $m[2]];
        }

        if (preg_match('/^(كاش|نقدي|نقدا|نقداً|cash)$/iu', $clean)) {
            return ['action' => 'set_payment', 'payment_type' => 'cash'];
        }

        if (preg_match('/^(آجل|اجل|أجل|ذمم|credit)$/iu', $clean)) {
            return ['action' => 'set_payment', 'payment_type' => 'credit'];
        }

        if (preg_match('/^(بنك|بنكك|شبكة|تحويل|بطاقة|card)$/iu', $clean)) {
            return ['action' => 'set_payment', 'payment_type' => 'card'];
        }

        return null;
    }

    protected function itemKey(string $name, string $unit): string
    {
        return $this->normalizeBasic($name) . '|' . $this->normalizeBasic($unit);
    }

    protected function normalizeBasic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ٱ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }

    protected function cacheKey(string $senderPhone): string
    {
        $digits = (string) preg_replace('/[^0-9]/', '', $senderPhone);

        return 'wa_draft_session:' . ($digits !== '' ? $digits : md5($senderPhone));
    }
}
