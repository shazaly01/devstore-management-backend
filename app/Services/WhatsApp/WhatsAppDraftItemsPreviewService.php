<?php

namespace App\Services\WhatsApp;

use App\Models\Item;

/**
 * عرض أصناف المسودة بترقيم موحد = ترتيب الصنف في رسالة المستخدم (نفس الرقم الذي تستخدمه أوامر احذف/بدّل/عدّل)،
 * مع ظهور الأصناف غير الموجودة في النظام داخل القائمة برقمها حتى يستطيع المستخدم حذفها أو استبدالها.
 */
class WhatsAppDraftItemsPreviewService
{
    public const COMPACT_THRESHOLD = 12;
    public const COMPACT_TAIL      = 5;

    public function __construct(
        protected WhatsAppCatalogMatcherService $matcher,
        protected WhatsAppMessageFormatter $fmt
    ) {}

    /**
     * قائمة أولية للأصناف المستخرجة قبل تحديد العميل/المورد أو نوع الفاتورة.
     *
     * @param  array<int, mixed>  $rawItems
     * @param  callable|null  $pricer  fn(Item $item, ?string $requestedUnit, array $row): ?array{unit_name: string, unit_price: float}
     * @return array{list: string, total: float, count: int, missing: int}
     */
    public function renderInitialList(array $rawItems, ?callable $pricer, string $missingHint): array
    {
        $rows    = [];
        $total   = 0.0;
        $missing = 0;
        $count   = 0;

        foreach (array_values($rawItems) as $idx => $raw) {
            if (!is_array($raw)) {
                continue;
            }

            $count++;
            $no   = $idx + 1;
            $name = trim((string) ($raw['name'] ?? ''));
            $qty  = (float) ($raw['qty'] ?? $raw['quantity'] ?? 0);
            $unit = isset($raw['unit']) ? trim((string) $raw['unit']) : null;
            $alt  = isset($raw['alt_name']) ? trim((string) $raw['alt_name']) : null;

            if ($name === '' || $qty <= 0) {
                $missing++;
                $rows[] = $this->missingRow($no, $name !== '' ? $name : 'صنف بدون اسم', 'الكمية ما واضحة، عدّلها أو احذفه');
                continue;
            }

            $match = $this->matcher->findItem($name, $alt !== '' ? $alt : null);
            /** @var Item|null $item */
            $item = $match['match'];

            if ($item === null) {
                $missing++;
                $rows[] = $this->missingRow($no, $name, $missingHint, $this->qtyText($qty, $unit));
                continue;
            }

            $details = [];
            $priced  = $pricer !== null ? $pricer($item, $unit !== '' ? $unit : null, $raw) : null;

            if (is_array($priced)) {
                $lineTotal = round($qty * (float) $priced['unit_price'], 2);
                $total     = round($total + $lineTotal, 2);
                $details[] = $this->qtyText($qty, (string) $priced['unit_name']) . ' × '
                    . number_format((float) $priced['unit_price'], 0) . ' = ' . number_format($lineTotal, 0);
            } else {
                $details[] = $this->qtyText($qty, $unit !== '' ? $unit : ($item->baseUnit?->name ?? null));
            }

            $details = array_merge($details, $this->matchHints($name, (string) $item->name, (bool) $match['fuzzy'], $match['alternatives'] ?? []));

            $rows[] = ['no' => $no, 'title' => (string) $item->name, 'details' => $details, 'missing' => false];
        }

        return [
            'list'    => $this->renderRows($rows, true),
            'total'   => $total,
            'count'   => $count,
            'missing' => $missing,
        ];
    }

    /**
     * تحويل صفوف مرقمة إلى كتل مفصولة بخط رفيع، مع وضع مختصر للقوائم الطويلة.
     *
     * @param  array<int, array{no: int, title: string, details: array<int, string>, missing: bool}>  $rows
     */
    public function renderRows(array $rows, bool $forceFull = false): string
    {
        usort($rows, fn ($a, $b) => $a['no'] <=> $b['no']);

        $prefix = null;
        if (!$forceFull && count($rows) > self::COMPACT_THRESHOLD) {
            $hidden = count($rows) - self::COMPACT_TAIL;
            $rows   = array_slice($rows, -self::COMPACT_TAIL);
            $prefix = $this->fmt->italic("...{$hidden} أصناف قبل دي") . ' · رسّل ' . $this->fmt->code('ملخص') . ' عشان تشوفهم كلهم';
        }

        $blocks = [];
        foreach ($rows as $row) {
            $title    = $row['missing'] ? '❌ ' . $this->fmt->bold($row['title']) : $this->fmt->bold($row['title']);
            $lines    = [$this->fmt->numberBadge((int) $row['no']) . ' ' . $title];
            foreach ($row['details'] as $detail) {
                $detail = trim((string) $detail);
                if ($detail !== '') {
                    $lines[] = $detail;
                }
            }
            $blocks[] = implode("\n", $lines);
        }

        $list = $this->fmt->itemList($blocks);

        return $prefix !== null ? $prefix . "\n" . $list : $list;
    }

    /**
     * سطور التنبيه للمطابقة التقريبية: ما قاله المستخدم والبدائل المشابهة.
     *
     * @param  array<int, string>  $alternatives
     * @return array<int, string>
     */
    public function matchHints(string $rawName, string $matchedName, bool $fuzzy, array $alternatives): array
    {
        $hints = [];
        $parts = [];

        if ($fuzzy && $rawName !== '' && $rawName !== $matchedName) {
            $parts[] = 'قلت: ' . $this->fmt->italic($rawName);
        }
        if (!empty($alternatives)) {
            $parts[] = 'في كمان: ' . implode('، ', $alternatives);
        }

        if (!empty($parts)) {
            $hints[] = '⚠️ ' . implode(' · ', $parts);
        }

        return $hints;
    }

    /**
     * سطر تلميح أوامر التصحيح (بالصوت إذا كانت معالجة الصوت مفعّلة).
     */
    public function editHint(): string
    {
        $aiMode        = strtolower(trim((string) config('services.whatsapp_ai.mode', 'deepseek')));
        $voiceEnabled  = in_array($aiMode, ['hybrid', 'gemini'], true) && trim((string) config('services.gemini.key', '')) !== '';
        $commands      = $this->fmt->code('احذف 2') . ' · ' . $this->fmt->code('بدّل 1 بـ [صنف]');

        return $voiceEnabled
            ? "✏️ صحّح بالصوت أو اكتب: {$commands}"
            : "✏️ للتصحيح اكتب: {$commands}";
    }

    /**
     * @return array{no: int, title: string, details: array<int, string>, missing: bool}
     */
    public function missingRow(int $no, string $name, string $hint, ?string $qtyText = null): array
    {
        $details = [];
        if ($qtyText !== null && $qtyText !== '') {
            $details[] = $qtyText;
        }
        $details[] = $hint;

        return ['no' => $no, 'title' => $name, 'details' => $details, 'missing' => true];
    }

    public function qtyText(float $qty, ?string $unit): string
    {
        $qtyStr = $this->fmt->qty($qty);
        $unit   = trim((string) $unit);

        return $unit !== '' ? "{$qtyStr} {$unit}" : $qtyStr;
    }
}
