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
        $selector = $this->normalizeSelector($selector, count($items));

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
        $selector = $this->normalizeSelector($selector, count($items));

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
     * استبدال صنف داخل الجلسة (برقم السطر أو الاسم) بصنف آخر مع الإبقاء على الكمية ما لم تُحدد كمية جديدة.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{items: array<int, array<string, mixed>>, replaced: ?string, with: ?string}
     */
    public function replaceItem(
        array $items,
        string $selector,
        string $newName,
        ?string $newAltName = null,
        ?float $newQty = null,
        ?string $newUnit = null
    ): array {
        $items   = array_values($items);
        $newName = trim($newName);
        $idx     = $this->resolveIndex($items, $selector);

        if ($idx === null || $newName === '') {
            return ['items' => $items, 'replaced' => null, 'with' => null];
        }

        $oldName = (string) ($items[$idx]['name'] ?? $selector);
        $items[$idx] = $this->buildReplacementRow($items[$idx], $newName, $newAltName, $newQty, $newUnit);

        return ['items' => $items, 'replaced' => $oldName, 'with' => $newName];
    }

    /**
     * تطبيق عدة تصحيحات من رسالة واحدة (نص أو صوت) على أصناف الجلسة.
     * تُحل جميع الأهداف أولاً على ترقيم المعاينة التي رآها المستخدم، ثم يُطبَّق
     * الاستبدال وتعديل الكمية، ثم الحذف تنازلياً حتى لا يتزحزح الترقيم أثناء التنفيذ.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, mixed>  $edits
     * @return array{items: array<int, array<string, mixed>>, notes: array<int, string>, failed: array<int, string>}
     */
    public function applyEdits(array $items, array $edits): array
    {
        $items    = array_values($items);
        $resolved = [];
        $failed   = [];

        foreach ($edits as $edit) {
            if (!is_array($edit)) {
                continue;
            }

            $action = (string) ($edit['action'] ?? '');
            $target = trim((string) ($edit['target'] ?? ''));
            if (!in_array($action, ['remove', 'replace', 'update_qty'], true) || $target === '') {
                continue;
            }

            $idx = $this->resolveIndex($items, $target);
            if ($idx === null) {
                $failed[] = $target;
                continue;
            }

            $resolved[] = ['idx' => $idx, 'edit' => $edit, 'action' => $action];
        }

        $notes   = [];
        $removed = [];

        foreach ($resolved as $row) {
            $idx  = $row['idx'];
            $edit = $row['edit'];

            if ($row['action'] === 'replace') {
                $newName = trim((string) ($edit['new_name'] ?? ''));
                if ($newName === '') {
                    $failed[] = (string) ($edit['target'] ?? '');
                    continue;
                }

                $oldName     = (string) ($items[$idx]['name'] ?? '');
                $newQty      = isset($edit['new_qty']) && is_numeric($edit['new_qty']) && (float) $edit['new_qty'] > 0 ? (float) $edit['new_qty'] : null;
                $items[$idx] = $this->buildReplacementRow(
                    $items[$idx],
                    $newName,
                    isset($edit['new_alt_name']) ? (string) $edit['new_alt_name'] : null,
                    $newQty,
                    isset($edit['new_unit']) ? (string) $edit['new_unit'] : null
                );
                $notes[] = 'بدّلت ' . ($idx + 1) . " (*{$oldName}*) بـ *{$newName}*";
                continue;
            }

            if ($row['action'] === 'update_qty') {
                $newQty = isset($edit['new_qty']) && is_numeric($edit['new_qty']) ? (float) $edit['new_qty'] : 0.0;
                if ($newQty <= 0) {
                    $failed[] = (string) ($edit['target'] ?? '');
                    continue;
                }

                $items[$idx]['qty'] = round($newQty, 4);
                $notes[] = 'عدّلت كمية *' . ($items[$idx]['name'] ?? '') . '* لـ ' . $this->formatNumber($newQty);
                continue;
            }

            $removed[$idx] = (string) ($items[$idx]['name'] ?? '');
        }

        krsort($removed);
        foreach ($removed as $idx => $name) {
            array_splice($items, $idx, 1);
            $notes[] = "حذفت *{$name}*";
        }

        return [
            'items'  => array_values($items),
            'notes'  => $notes,
            'failed' => array_values(array_unique(array_filter($failed, fn ($f) => trim((string) $f) !== ''))),
        ];
    }

    /**
     * سطر سياق مضغوط يُضاف لرسالة المستخدم فقط للحفاظ على Prompt Caching،
     * مع قائمة الأصناف المرقمة حتى يربط الذكاء الاصطناعي الإشارة الصوتية ("التالت"، "الأموكسيل") بالسطر الصحيح.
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
        $items = array_values(is_array($session['items'] ?? null) ? $session['items'] : []);
        $count = count($items);

        $listed = [];
        foreach (array_slice($items, 0, 30) as $idx => $row) {
            $name = trim(str_replace(['|', ']', '[', "\n"], ' ', (string) ($row['name'] ?? '')));
            $listed[] = ($idx + 1) . '=' . mb_substr($name, 0, 40);
        }
        $itemsPart = !empty($listed) ? ', DRAFT_ITEMS: ' . implode(' | ', $listed) : '';

        return "[OPEN_DRAFT_SESSION: type={$type}, party={$party}, items_count={$count}{$itemsPart}]";
    }

    /**
     * تحويل محدد الصنف (رقم بالأرقام الهندية، ترتيب بالكلام مثل "التالت"، "الأخير"، "الصنف 3") إلى رقم سطر إن أمكن.
     */
    public function normalizeSelector(string $selector, int $itemsCount = 0): string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', $selector));
        $clean = strtr($clean, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        $clean = trim((string) preg_replace('/^(?:الصنف|صنف|السطر|سطر|البند|بند|رقم)\s+/u', '', $clean));
        $clean = trim((string) preg_replace('/^(?:الصنف|صنف|السطر|سطر|البند|بند|رقم)\s+/u', '', $clean));

        if (ctype_digit($clean)) {
            return $clean;
        }

        $norm = str_replace(['أ', 'إ', 'آ', 'ة'], ['ا', 'ا', 'ا', 'ه'], $clean);
        $norm = trim((string) preg_replace('/^(?:ال)?(?:صنف|سطر|بند)\s+/u', '', $norm));

        $ordinals = [
            '/^(?:ال)?اول$|^اول\s+(?:صنف|واحد)$/u'   => 1,
            '/^(?:ال)?(?:تاني|ثاني)$/u'              => 2,
            '/^(?:ال)?(?:تالت|ثالث)$/u'              => 3,
            '/^(?:ال)?رابع$/u'                       => 4,
            '/^(?:ال)?خامس$/u'                       => 5,
            '/^(?:ال)?سادس$/u'                       => 6,
            '/^(?:ال)?سابع$/u'                       => 7,
            '/^(?:ال)?(?:تامن|ثامن)$/u'              => 8,
            '/^(?:ال)?تاسع$/u'                       => 9,
            '/^(?:ال)?عاشر$/u'                       => 10,
        ];

        foreach ($ordinals as $pattern => $number) {
            if (preg_match($pattern, $norm)) {
                return (string) $number;
            }
        }

        if ($itemsCount > 0 && preg_match('/^(?:(?:ال)?اخير|اخر\s+(?:صنف|واحد)|اخر)$/u', $norm)) {
            return (string) $itemsCount;
        }

        return $clean;
    }

    /**
     * حل محدد الصنف إلى فهرس داخل قائمة الأصناف (رقم سطر أو تطابق بالاسم/الاسم البديل).
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    public function resolveIndex(array $items, string $selector): ?int
    {
        $items    = array_values($items);
        $selector = $this->normalizeSelector($selector, count($items));

        if ($selector === '' || empty($items)) {
            return null;
        }

        if (ctype_digit($selector)) {
            $idx = (int) $selector - 1;

            return isset($items[$idx]) ? $idx : null;
        }

        $needle = $this->normalizeBasic($selector);
        foreach ($items as $idx => $row) {
            $haystack = $this->normalizeBasic((string) ($row['name'] ?? ''));
            $altHay   = $this->normalizeBasic((string) ($row['alt_name'] ?? ''));

            if ($haystack !== '' && (str_contains($haystack, $needle) || str_contains($needle, $haystack))) {
                return $idx;
            }

            if ($altHay !== '' && (str_contains($altHay, $needle) || str_contains($needle, $altHay))) {
                return $idx;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $oldRow
     * @return array<string, mixed>
     */
    protected function buildReplacementRow(
        array $oldRow,
        string $newName,
        ?string $newAltName,
        ?float $newQty,
        ?string $newUnit
    ): array {
        $row         = $oldRow;
        $row['name'] = $newName;

        $alt = trim((string) $newAltName);
        if ($alt !== '') {
            $row['alt_name'] = $alt;
        } else {
            unset($row['alt_name']);
        }

        if ($newQty !== null && $newQty > 0) {
            $row['qty'] = round($newQty, 4);
        }

        $unit = trim((string) $newUnit);
        if ($unit !== '') {
            $row['unit'] = $unit;
        }

        return $row;
    }

    protected function formatNumber(float $value): string
    {
        return fmod($value, 1.0) == 0.0
            ? number_format($value, 0)
            : rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.');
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

        $persona = app(WhatsAppPersonaService::class);

        if ($persona->isConfirmWord($clean)) {
            return ['action' => 'confirm'];
        }

        if ($persona->isCancelWord($clean)) {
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

        // استبدال صنف: "بدّل 3 بـ فولتارين 75" أو "استبدل البنادول ب بنادول إكسترا"
        if (preg_match('/^(?:استبدل|إستبدل|بدل|بدّل|غير|غيّر)\s+(.+?)\s+(?:بـ\s*|ب\s+|الى\s+|إلى\s+|لـ\s*)(.+)$/iu', $clean, $m)) {
            return ['action' => 'replace', 'selector' => trim($m[1]), 'new_name' => trim($m[2])];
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
