<?php

namespace App\Services\WhatsApp;

class WhatsAppMessageFormatter
{
    public const CURRENCY = 'ج.س';
    public const SAFE_MAX_LENGTH = 3500;
    public const HEADER_DIVIDER = '━━━━━━━━━━━━';
    public const ITEM_DIVIDER = '──────────';

    public function currency(): string
    {
        return self::CURRENCY;
    }

    /**
     * فاصل أفقي قصير أنيق لا يلتف على شاشات الهواتف الصغيرة.
     */
    public function divider(bool $heavy = false): string
    {
        return $heavy ? self::HEADER_DIVIDER : self::ITEM_DIVIDER;
    }

    /**
     * عنوان بارز مع سطر فرعي اختياري وفاصل عريض قصير أسفله.
     */
    public function header(string $emoji, string $title, ?string $subtitle = null): string
    {
        $prefix = trim($emoji) !== '' ? trim($emoji) . ' ' : '';
        $lines  = [$prefix . $this->bold($title)];

        if ($subtitle !== null && trim($subtitle) !== '') {
            $lines[] = $this->cleanText($subtitle);
        }

        $lines[] = self::HEADER_DIVIDER;

        return implode("\n", $lines);
    }

    /**
     * تنسيق عريض آمن يمنع كسر الوسم عبر عدة أسطر أو تداخل النجوم.
     */
    public function bold(string $text): string
    {
        $clean = str_replace('*', '', $this->collapseSingleLine($text));

        return $clean !== '' ? "*{$clean}*" : '';
    }

    /**
     * تنسيق مائل آمن يمنع تداخل علامات واتساب داخل النص المائل.
     */
    public function italic(string $text): string
    {
        $clean = str_replace(['_', '*', '`'], '', $this->collapseSingleLine($text));

        return $clean !== '' ? "_{$clean}_" : '';
    }

    /**
     * تنسيق نص أحادي العرض آمن للأكواد والأوامر القابلة للنسخ.
     */
    public function code(string $text): string
    {
        $clean = str_replace('`', '', $this->collapseSingleLine($text));

        return $clean !== '' ? "`{$clean}`" : '';
    }

    /**
     * تنسيق المبالغ المالية بالعملة الموحدة (ج.س).
     */
    public function money(float $amount, bool $withCurrency = true, int $decimals = 0): string
    {
        if (abs($amount) < 0.00001) {
            $amount = 0.0;
        }

        $formatted = number_format($amount, $decimals);

        return $withCurrency ? "{$formatted} " . self::CURRENCY : $formatted;
    }

    /**
     * تنسيق الكميات والأرقام مع إزالة الأصفار الزائدة بعد الفاصلة العشرية.
     */
    public function qty(float $value, int $maxDecimals = 2): string
    {
        if (abs($value) < 0.00001) {
            return '0';
        }

        if (fmod($value, 1.0) == 0.0) {
            return number_format($value, 0);
        }

        return rtrim(rtrim(number_format($value, $maxDecimals, '.', ','), '0'), '.');
    }

    /**
     * تنسيق النسب المئوية بدون رمز هروب زائد أو تعارض اتجاه.
     */
    public function percent(float $value, int $decimals = 1): string
    {
        if (abs($value) < 0.00001) {
            return '0%';
        }

        $formatted = number_format($value, $decimals);
        if (str_contains($formatted, '.')) {
            $formatted = rtrim(rtrim($formatted, '0'), '.');
        }

        return "{$formatted}%";
    }

    /**
     * نص مقارنة واضح الاتجاه (تجنب قلب إشارات + و - مع النص العربي).
     */
    public function deltaComparison(float $diff, float $percent): string
    {
        if (abs($diff) < 0.0001) {
            return 'مطابق لأمس';
        }

        $pctText    = $this->percent(abs($percent), 1);
        $amountText = $this->money(abs($diff), true, 0);

        if ($diff > 0) {
            return "📈 ارتفاع {$pctText} (زيادة {$amountText})";
        }

        return "📉 انخفاض {$pctText} (نقص {$amountText})";
    }

    /**
     * عنصر مرقم واضح بدون مسافات بادئة متذبذبة على الهواتف المتمركزة أو العربية.
     *
     * @param  array<int, string>  $details
     */
    public function numbered(int $num, string $title, array $details = []): string
    {
        $lines = [$this->numberBadge($num) . ' ' . $this->bold($title)];

        foreach ($details as $detail) {
            $trimmed = trim($detail);
            if ($trimmed !== '') {
                $lines[] = $trimmed;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * فصل عناصر القائمة بفاصل رفيع قصير أنيق لا يلتف على شاشة الهاتف.
     *
     * @param  array<int, string|null>  $items
     */
    public function itemList(array $items): string
    {
        $clean = [];

        foreach ($items as $item) {
            if ($item === null) {
                continue;
            }

            $trimmed = trim($item);
            if ($trimmed !== '') {
                $clean[] = $trimmed;
            }
        }

        return implode("\n" . self::ITEM_DIVIDER . "\n", $clean);
    }

    /**
     * شارة الترقيم: أرقام الإيموجي (1️⃣..🔟) حتى 10 ثم رقم عادي واضح.
     */
    public function numberBadge(int $num): string
    {
        $keycaps = [1 => '1️⃣', 2 => '2️⃣', 3 => '3️⃣', 4 => '4️⃣', 5 => '5️⃣', 6 => '6️⃣', 7 => '7️⃣', 8 => '8️⃣', 9 => '9️⃣', 10 => '🔟'];

        return $keycaps[$num] ?? "▫️ {$num}.";
    }

    /**
     * تجميع بطاقة التقرير بأسطر فارغة بين الأقسام (أخف على شاشة الهاتف)،
     * مع إبقاء الفاصل العريض أسفل العنوان فقط أو حيث يضعه القسم صراحة.
     *
     * @param  array<int, string|null>  $sections
     */
    public function card(array $sections): string
    {
        return $this->joinSections($sections);
    }

    /**
     * فاصل عريض صريح كقسم مستقل داخل البطاقة (مثل الفصل بين قائمة الأصناف والإجمالي).
     */
    public function heavyDivider(): string
    {
        return self::HEADER_DIVIDER;
    }

    /**
     * اقتباس واتساب (شريط جانبي) لسطر أو عدة أسطر.
     */
    public function quote(string $text): string
    {
        $lines = preg_split('/\R/u', trim($text)) ?: [];
        $out   = [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '') {
                $out[] = '> ' . $line;
            }
        }

        return implode("\n", $out);
    }

    /**
     * تاريخ مقروء بالعربية مثل: الثلاثاء 22 ديسمبر (مع السنة إذا لم تكن السنة الحالية).
     */
    public function friendlyDate(\Carbon\CarbonInterface|string $date, bool $withDayName = true): string
    {
        $carbon = $date instanceof \Carbon\CarbonInterface
            ? $date->copy()
            : \Carbon\Carbon::parse($date);

        $format = ($withDayName ? 'dddd ' : '') . 'D MMMM';
        if ((int) $carbon->format('Y') !== (int) now()->format('Y')) {
            $format .= ' YYYY';
        }

        return $carbon->locale('ar')->isoFormat($format);
    }

    /**
     * ضبط اتجاه الأسطر التي تبدأ بحرف لاتيني (مثل أسماء الأصناف الإنجليزية) لتظهر من اليمين
     * بإضافة علامة RLM غير المرئية في بداية السطر، دون المساس بأسطر تبدأ برموز تنسيق واتساب.
     */
    public function rtlSafe(string $text): string
    {
        $lines = explode("\n", $text);

        foreach ($lines as $idx => $line) {
            if ($line === '' || str_starts_with($line, "\u{200F}")) {
                continue;
            }

            // رموز التنسيق في بداية السطر (عريض/مائل/شطب/كود/اقتباس/قائمة) تتعطل إذا سبقها حرف خفي
            if (preg_match('/^(?:[*_~`>]|- )/u', $line)) {
                continue;
            }

            if (!preg_match('/[A-Za-z\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $line, $m)) {
                continue;
            }

            if (preg_match('/^[A-Za-z]$/', $m[0])) {
                $lines[$idx] = "\u{200F}" . $line;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * تنسيق التاريخ بالعربية دون انقلاب AM/PM وإخفاء وقت منتصف الليل الفارغ.
     */
    public function formatDate(\Carbon\CarbonInterface|string $date): string
    {
        $carbon = $date instanceof \Carbon\CarbonInterface
            ? $date
            : \Carbon\Carbon::parse($date);

        if ($carbon->format('H:i') === '00:00') {
            return $carbon->format('Y/m/d');
        }

        $period = $carbon->format('A') === 'AM' ? 'ص' : 'م';

        return $carbon->format('Y/m/d') . ' · ' . $carbon->format('h:i') . " {$period}";
    }

    /**
     * دمج أقسام الرسالة مع احترام الفاصل العريض أسفل العنوان إن وُجد.
     *
     * @param  array<int, string|null>  $sections
     */
    public function joinSections(array $sections): string
    {
        $clean = [];

        foreach ($sections as $section) {
            if ($section === null) {
                continue;
            }

            $trimmed = trim($section);
            if ($trimmed !== '') {
                $clean[] = $trimmed;
            }
        }

        if (empty($clean)) {
            return '';
        }

        $out = $clean[0];
        for ($i = 1, $count = count($clean); $i < $count; $i++) {
            $prevEndsWithDivider = str_ends_with($clean[$i - 1], self::HEADER_DIVIDER)
                || str_ends_with($clean[$i - 1], self::ITEM_DIVIDER)
                || str_starts_with($clean[$i], self::HEADER_DIVIDER);
            $out .= ($prevEndsWithDivider ? "\n" : "\n\n") . $clean[$i];
        }

        return $out;
    }

    /**
     * تقسيم الرسالة الطويلة بذكاء تحت الحد الآمن للبوابة المركزية (4096 حرفاً).
     *
     * @return array<int, string>
     */
    public function splitMessage(string $text, int $maxLength = self::SAFE_MAX_LENGTH): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }

        $maxLength = max(200, $maxLength);
        if (mb_strlen($text, 'UTF-8') <= $maxLength) {
            return [$text];
        }

        // حجز مساحة لبادئة ترقيم الأجزاء مثل "(1/2)\n"
        $budget = max(180, $maxLength - 16);
        $chunks = [];
        $rest   = $text;

        while (mb_strlen($rest, 'UTF-8') > $budget) {
            $slice = mb_substr($rest, 0, $budget, 'UTF-8');

            // تفضيل القطع عند نهاية فقرة ثم نهاية سطر ثم مسافة
            $cutPos = $this->findLastBreak($slice, "\n\n", (int) ($budget * 0.4));
            if ($cutPos === null) {
                $cutPos = $this->findLastBreak($slice, "\n", (int) ($budget * 0.4));
            }
            if ($cutPos === null) {
                $cutPos = $this->findLastBreak($slice, ' ', (int) ($budget * 0.5));
            }

            if ($cutPos === null || $cutPos <= 0) {
                $chunk = $slice;
                $rest  = ltrim(mb_substr($rest, $budget, null, 'UTF-8'));
            } else {
                $chunk = rtrim(mb_substr($rest, 0, $cutPos, 'UTF-8'));
                $rest  = ltrim(mb_substr($rest, $cutPos, null, 'UTF-8'));
            }

            if ($chunk !== '') {
                $chunks[] = $chunk;
            }
        }

        if ($rest !== '') {
            $chunks[] = $rest;
        }

        $total = count($chunks);
        if ($total <= 1) {
            return $chunks;
        }

        $numbered = [];
        foreach ($chunks as $idx => $chunk) {
            $part       = $idx + 1;
            $numbered[] = "({$part}/{$total})\n{$chunk}";
        }

        return $numbered;
    }

    public function cleanText(string $text): string
    {
        return trim((string) preg_replace('/[ \t]+/u', ' ', $text));
    }

    protected function collapseSingleLine(string $text): string
    {
        $single = preg_replace('/\R+/u', ' ', $text);

        return $this->cleanText((string) $single);
    }

    protected function findLastBreak(string $haystack, string $delimiter, int $minPos): ?int
    {
        $pos = mb_strrpos($haystack, $delimiter, 0, 'UTF-8');

        if ($pos === false || $pos < $minPos) {
            return null;
        }

        return $pos;
    }
}
