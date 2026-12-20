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
        $lines = ['▫️ ' . $this->bold("{$num}. {$title}")];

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
     * تجميع بطاقة التقرير بفواصل عريضة قصيرة بين الأقسام الرئيسية دون تكرار الفاصل.
     *
     * @param  array<int, string|null>  $sections
     */
    public function card(array $sections): string
    {
        $clean = [];

        foreach ($sections as $section) {
            if ($section === null) {
                continue;
            }

            $trimmed = trim($section);
            if ($trimmed === '') {
                continue;
            }

            // تجنب تكرار الفاصل العريض إذا كان القسم (مثل header) ينتهي به مسبقاً
            if (str_ends_with($trimmed, self::HEADER_DIVIDER)) {
                $trimmed = rtrim(mb_substr($trimmed, 0, mb_strlen($trimmed, 'UTF-8') - mb_strlen(self::HEADER_DIVIDER, 'UTF-8'), 'UTF-8'));
            }

            if ($trimmed !== '') {
                $clean[] = $trimmed;
            }
        }

        return implode("\n" . self::HEADER_DIVIDER . "\n", $clean);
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
                || str_ends_with($clean[$i - 1], self::ITEM_DIVIDER);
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
