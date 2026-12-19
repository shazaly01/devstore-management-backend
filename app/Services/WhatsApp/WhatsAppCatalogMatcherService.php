<?php

namespace App\Services\WhatsApp;

use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\Supplier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class WhatsAppCatalogMatcherService
{
    public const ITEM_INDEX_CACHE_KEY = 'wa_catalog_item_index_v2';
    public const ITEM_INDEX_TTL_SECS  = 600; // 10 دقائق

    /**
     * أسماء الحروف الإنجليزية المكتوبة بالعربي (بعد التطبيع) لتحويل الاختصارات مثل:
     * "بي ان سي" -> bnc ، "اتش دي ام اي" -> hdmi ، "دي في ار" -> dvr ، "ال اي دي" -> led.
     *
     * @var array<string, array<int, string>>
     */
    protected const ARABIC_LETTER_MAP = [
        'ايه'   => ['a'],
        'اي'    => ['i', 'e', 'a'],
        'بي'    => ['b'],
        'سي'    => ['c'],
        'دي'    => ['d'],
        'اف'    => ['f'],
        'جي'    => ['g'],
        'جيه'   => ['g'],
        'اتش'   => ['h'],
        'كي'    => ['k'],
        'كيه'   => ['k'],
        'ال'    => ['l'],
        'ام'    => ['m'],
        'ان'    => ['n'],
        'او'    => ['o'],
        'كيو'   => ['q'],
        'ار'    => ['r'],
        'اس'    => ['s'],
        'تي'    => ['t'],
        'يو'    => ['u'],
        'في'    => ['f'],
        'دبليو' => ['w'],
        'اكس'   => ['x'],
        'واي'   => ['y'],
        'زد'    => ['z'],
        'زي'    => ['z'],
    ];

    /**
     * مسح فهرس الأصناف المؤقت فوراً عند إنشاء/تعديل/حذف أي صنف.
     */
    public static function forgetItemCache(): void
    {
        Cache::forget(self::ITEM_INDEX_CACHE_KEY);
    }

    /**
     * مطابقة الصنف عبر الباركود ← الفهرس المخبأ (عربي/إنجليزي + Token Matching + أوزان وأحجام + صوتي).
     *
     * @param  array<int, string>  $with
     * @return array{match: ?Item, ambiguous: bool, fuzzy: bool, alternatives: array<int, string>}
     */
    public function findItem(
        string $primarySearch,
        ?string $altSearch = null,
        array $with = ['baseUnit', 'units.unit', 'units.prices', 'barcodes']
    ): array {
        $primary = trim($primarySearch);
        $alt     = trim((string) ($altSearch ?? ''));

        if ($primary === '' && $alt === '') {
            return ['match' => null, 'ambiguous' => false, 'fuzzy' => false, 'alternatives' => []];
        }

        // 1. فحص الباركود المباشر أولاً (دقة 100%)
        if ($primary !== '') {
            $barcodeItemId = ItemBarcode::query()
                ->where('barcode', $primary)
                ->value('item_id');

            if ($barcodeItemId) {
                $barcodeItem = Item::query()->with($with)->where('is_active', true)->find($barcodeItemId);
                if ($barcodeItem) {
                    return ['match' => $barcodeItem, 'ambiguous' => false, 'fuzzy' => false, 'alternatives' => []];
                }
            }
        }

        $index = $this->getItemIndex();
        if (empty($index)) {
            return ['match' => null, 'ambiguous' => false, 'fuzzy' => false, 'alternatives' => []];
        }

        // 2. تسجيل نقاط لكل من الاسم الأصلي والاسم البديل (عربي ⇄ إنجليزي) واختيار الأعلى دقة
        $candidates = [];

        if ($primary !== '') {
            $candidates = $this->scoreIndex($index, $primary);
        }

        if ($alt !== '' && mb_strtolower($alt) !== mb_strtolower($primary)) {
            $altCandidates = $this->scoreIndex($index, $alt);
            if (!empty($altCandidates)) {
                $topPrimary = $candidates[0]['score'] ?? 0.0;
                $topAlt     = $altCandidates[0]['score'] ?? 0.0;

                if ($topAlt > $topPrimary + 1.0) {
                    $candidates = $altCandidates;
                }
            }
        }

        if (empty($candidates)) {
            return ['match' => null, 'ambiguous' => false, 'fuzzy' => false, 'alternatives' => []];
        }

        $top      = $candidates[0];
        $topModel = Item::query()->with($with)->where('is_active', true)->find($top['id']);

        if (!$topModel) {
            return ['match' => null, 'ambiguous' => false, 'fuzzy' => false, 'alternatives' => []];
        }

        $isExact      = (bool) $top['exact'];
        $secondScore  = $candidates[1]['score'] ?? 0.0;
        $isAmbiguous  = !$isExact && count($candidates) > 1 && ($top['score'] - $secondScore) < 12.0;
        $isFuzzy      = !$isExact && ($isAmbiguous || (float) $top['score'] < 90.0);
        $alternatives = ($isAmbiguous && count($candidates) > 1)
            ? array_map(fn (array $row): string => (string) $row['name'], array_slice($candidates, 1, 2))
            : [];

        return [
            'match'        => $topModel,
            'ambiguous'    => $isAmbiguous,
            'fuzzy'        => $isFuzzy,
            'alternatives' => $alternatives,
        ];
    }

    /**
     * البحث الذكي عن عدة أصناف مطابقة مرتبة بالدقة (للاستعلام عن الرصيد والسعر والتوفر).
     *
     * @param  array<int, string>  $with
     * @return Collection<int, Item>
     */
    public function searchItems(
        string $primarySearch,
        ?string $altSearch = null,
        int $limit = 5,
        array $with = ['baseUnit', 'units.unit', 'units.prices.priceList', 'stocks.store']
    ): Collection {
        $primary = trim($primarySearch);
        $alt     = trim((string) ($altSearch ?? ''));

        if ($primary === '' && $alt === '') {
            return collect();
        }

        if ($primary !== '') {
            $barcodeItemId = ItemBarcode::query()
                ->where('barcode', $primary)
                ->value('item_id');

            if ($barcodeItemId) {
                $barcodeItem = Item::query()->with($with)->where('is_active', true)->find($barcodeItemId);
                if ($barcodeItem) {
                    return collect([$barcodeItem]);
                }
            }
        }

        $index = $this->getItemIndex();
        if (empty($index)) {
            return collect();
        }

        $scoredById = [];
        foreach ([$primary, $alt] as $term) {
            if ($term === '') {
                continue;
            }
            foreach ($this->scoreIndex($index, $term) as $row) {
                $id = (int) $row['id'];
                if (!isset($scoredById[$id]) || $row['score'] > $scoredById[$id]['score']) {
                    $scoredById[$id] = $row;
                }
            }
        }

        if (empty($scoredById)) {
            return collect();
        }

        $ranked = array_values($scoredById);
        usort($ranked, function (array $a, array $b): int {
            if ($a['exact'] !== $b['exact']) {
                return $a['exact'] ? -1 : 1;
            }

            return $b['score'] <=> $a['score'];
        });

        $ids = array_map(
            fn (array $row): int => (int) $row['id'],
            array_slice($ranked, 0, max(1, $limit))
        );

        $models = Item::query()
            ->with($with)
            ->where('is_active', true)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $ordered = collect();
        foreach ($ids as $id) {
            if ($models->has($id)) {
                $ordered->push($models->get($id));
            }
        }

        return $ordered;
    }

    /**
     * البحث عن العميل مع كشف تعدد النتائج المتشابهة.
     *
     * @return array{match: ?Customer, ambiguous: bool, alternatives: array<int, string>}
     */
    public function findCustomer(string $search): array
    {
        return $this->findParty(Customer::class, $search);
    }

    /**
     * البحث عن المورد مع كشف تعدد النتائج المتشابهة.
     *
     * @return array{match: ?Supplier, ambiguous: bool, alternatives: array<int, string>}
     */
    public function findSupplier(string $search): array
    {
        return $this->findParty(Supplier::class, $search);
    }

    /**
     * @param  class-string<Customer|Supplier>  $modelClass
     * @return array{match: Customer|Supplier|null, ambiguous: bool, alternatives: array<int, string>}
     */
    protected function findParty(string $modelClass, string $search): array
    {
        $trimmed    = trim($search);
        $normalized = $this->normalizeBasicArabic($trimmed);

        $candidates = $modelClass::query()
            ->where(function ($q) use ($trimmed, $normalized) {
                $q->where('name', 'like', "%{$trimmed}%")
                    ->orWhere('phone', 'like', "%{$trimmed}%")
                    ->orWhereRaw(
                        "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                        ["%{$normalized}%"]
                    );
            })
            ->orderByRaw('CASE WHEN name = ? THEN 1 WHEN name LIKE ? THEN 2 ELSE 3 END', [$trimmed, "{$trimmed}%"])
            ->limit(4)
            ->get();

        if ($candidates->isEmpty()) {
            return ['match' => null, 'ambiguous' => false, 'alternatives' => []];
        }

        $first        = $candidates->first();
        $isExact      = $this->normalizeBasicArabic((string) $first->name) === $normalized || (string) $first->phone === $trimmed;
        $ambiguous    = !$isExact && $candidates->count() > 1;
        $alternatives = $ambiguous ? $candidates->slice(1)->pluck('name')->values()->all() : [];

        return [
            'match'        => $first,
            'ambiguous'    => $ambiguous,
            'alternatives' => $alternatives,
        ];
    }

    /**
     * جلب أو بناء الفهرس المصغر لكل الأصناف النشطة (بدون حد 500 صنف).
     *
     * @return array<int, array{id: int, name: string, norm: string, phonetic: string, tokens: array<int, string>, collapsed_norm: string, collapsed_tokens: array<int, string>, acronym_variants: array<int, string>, numbers: array<int, string>}>
     */
    public function getItemIndex(): array
    {
        return Cache::remember(self::ITEM_INDEX_CACHE_KEY, self::ITEM_INDEX_TTL_SECS, function (): array {
            $rows  = Item::query()->select(['id', 'name'])->where('is_active', true)->orderBy('id')->get();
            $index = [];

            foreach ($rows as $row) {
                $norm = $this->normalizeForMatching((string) $row->name);
                if ($norm === '') {
                    continue;
                }

                $orderedTokens = $this->tokenizeOrdered($norm);
                $tokens        = array_values(array_unique($orderedTokens));
                $acronymData   = $this->buildAcronymData($orderedTokens);

                $index[] = [
                    'id'               => (int) $row->id,
                    'name'             => (string) $row->name,
                    'norm'             => $norm,
                    'phonetic'         => $this->toPhonetic($norm),
                    'tokens'           => $tokens,
                    'collapsed_norm'   => $acronymData['collapsed_norm'],
                    'collapsed_tokens' => $acronymData['collapsed_tokens'],
                    'acronym_variants' => $acronymData['variants'],
                    'numbers'          => $this->extractNumbers($tokens),
                ];
            }

            return $index;
        });
    }

    /**
     * @param  array<int, array{id: int, name: string, norm: string, phonetic: string, tokens: array<int, string>, collapsed_norm: string, collapsed_tokens: array<int, string>, acronym_variants: array<int, string>, numbers: array<int, string>}>  $index
     * @return array<int, array{id: int, name: string, score: float, exact: bool}>
     */
    protected function scoreIndex(array $index, string $query): array
    {
        $queryNorm = $this->normalizeForMatching($query);
        if ($queryNorm === '') {
            return [];
        }

        $queryPhonetic      = $this->toPhonetic($queryNorm);
        $queryOrderedTokens = $this->tokenizeOrdered($queryNorm);
        $queryTokens        = array_values(array_unique($queryOrderedTokens));
        $queryAcronyms      = $this->buildAcronymData($queryOrderedTokens);
        $queryNumbers       = $this->extractNumbers($queryTokens);
        $results            = [];

        foreach ($index as $entry) {
            // تطابق تام بعد التطبيع (يعالج الأرقام الهندية واختصارات الوحدات والـ التعريف)
            if ($entry['norm'] === $queryNorm) {
                $results[] = [
                    'id'    => $entry['id'],
                    'name'  => $entry['name'],
                    'score' => 100.0,
                    'exact' => true,
                ];
                continue;
            }

            $score = $this->computeSimilarityScore(
                $queryNorm,
                $queryPhonetic,
                $queryTokens,
                $queryAcronyms,
                $queryNumbers,
                $entry
            );

            if ($score >= 66.0) {
                $results[] = [
                    'id'    => $entry['id'],
                    'name'  => $entry['name'],
                    'score' => round($score, 2),
                    'exact' => false,
                ];
            }
        }

        usort($results, function (array $a, array $b): int {
            if ($a['exact'] !== $b['exact']) {
                return $a['exact'] ? -1 : 1;
            }

            return $b['score'] <=> $a['score'];
        });

        return array_slice($results, 0, 5);
    }

    /**
     * @param  array<int, string>  $queryTokens
     * @param  array{collapsed_norm: string, collapsed_tokens: array<int, string>, variants: array<int, string>}  $queryAcronyms
     * @param  array<int, string>  $queryNumbers
     * @param  array{id: int, name: string, norm: string, phonetic: string, tokens: array<int, string>, collapsed_norm: string, collapsed_tokens: array<int, string>, acronym_variants: array<int, string>, numbers: array<int, string>}  $entry
     */
    protected function computeSimilarityScore(
        string $queryNorm,
        string $queryPhonetic,
        array $queryTokens,
        array $queryAcronyms,
        array $queryNumbers,
        array $entry
    ): float {
        // 1. تسجيل تطابق الكلمات المستقل عن الترتيب (Token Matching)
        $tokenScore = $this->computeTokenScore($queryTokens, $entry['tokens']);

        if (str_contains($entry['norm'], $queryNorm) || str_contains($queryNorm, $entry['norm'])) {
            $precision  = count($entry['tokens']) > 0 ? min(1.0, count($queryTokens) / count($entry['tokens'])) : 0.0;
            $tokenScore = max($tokenScore, 84.0 + ($precision * 10.0));
        }

        // 1.5 مطابقة الاختصارات الصوتية ثنائية الاتجاه (مثل: "بي ان سي" <-> "BNC" / "PNC", "اتش دي ام اي" <-> "HDMI")
        $acronymScore = 0.0;
        if (!empty($entry['acronym_variants']) || !empty($queryAcronyms['variants'])) {
            $entryPool = array_values(array_unique(array_merge(
                $entry['collapsed_tokens'],
                $entry['acronym_variants']
            )));
            $queryPool = array_values(array_unique(array_merge(
                $queryAcronyms['collapsed_tokens'],
                $queryAcronyms['variants']
            )));

            // تطابق كامل بعد طيّ الاختصارات (مثل: "bnc كاميرات" == "بى ان سى كاميرات")
            $qCol = $queryAcronyms['collapsed_norm'];
            $eCol = $entry['collapsed_norm'];
            if ($qCol !== '' && $eCol !== '' && $this->normalizeLatinAcronymsInText($qCol) === $this->normalizeLatinAcronymsInText($eCol)) {
                $acronymScore = 96.0;
            } else {
                $collapsedTokenScore = $this->computeCollapsedTokenScore(
                    $queryAcronyms['collapsed_tokens'],
                    $entry['collapsed_tokens'],
                    $queryAcronyms['variants'],
                    $entry['acronym_variants']
                );
                $acronymScore = $collapsedTokenScore;

                // تطابق اختصار مباشر عندما يكتفي المستخدم بكتابة الاختصار فقط (مثل: "bnc" -> "بى ان سى كاميرات")
                if (count($queryAcronyms['collapsed_tokens']) === 1) {
                    $sharedVariants = array_intersect(
                        array_map(fn (string $t): string => $this->normalizeLatinAcronym($t), $queryPool),
                        array_map(fn (string $t): string => $this->normalizeLatinAcronym($t), $entryPool)
                    );
                    foreach ($sharedVariants as $shared) {
                        if ($this->isLatinAcronym($shared)) {
                            $ratio = count($entry['collapsed_tokens']) > 0
                                ? min(1.0, 1.0 / count($entry['collapsed_tokens']))
                                : 0.0;
                            $acronymScore = max($acronymScore, 84.0 + ($ratio * 10.0));
                            break;
                        }
                    }
                }
            }
        }

        // 2. تشابه صوتي للجملة الكاملة (ممتاز للأخطاء الإملائية في كلمة واحدة مثل اوقمنتين ← أوجمنتين)
        $phoneticScore = 0.0;
        if (mb_strlen($queryPhonetic) >= 3 && mb_strlen($entry['phonetic']) >= 3) {
            similar_text($queryPhonetic, $entry['phonetic'], $phoneticScore);
        }

        $score = max($tokenScore, $acronymScore, $phoneticScore);

        // 3. حماية الأحجام والتركيزات (مثل 400ml مقابل 200ml و500mg مقابل 1000mg)
        if (!empty($queryNumbers) && !empty($entry['numbers'])) {
            $matchingNumbers = array_intersect($queryNumbers, $entry['numbers']);
            if (!empty($matchingNumbers)) {
                $score += 10.0;
            } else {
                $score -= 30.0;
            }
        }

        return min(99.0, $score);
    }

    /**
     * @param  array<int, string>  $queryTokens
     * @param  array<int, string>  $entryTokens
     */
    protected function computeTokenScore(array $queryTokens, array $entryTokens): float
    {
        $matchedWeight = 0.0;
        $qCount        = count($queryTokens);
        $cCount        = count($entryTokens);

        if ($qCount === 0 || $cCount === 0) {
            return 0.0;
        }

        foreach ($queryTokens as $qToken) {
            $bestTokenScore = 0.0;
            $qIsNumber      = is_numeric($qToken);
            $qPhon          = $qIsNumber ? $qToken : $this->toPhonetic($qToken);
            $qAcronymNorm   = $this->isLatinAcronym($qToken) ? $this->normalizeLatinAcronym($qToken) : null;

            foreach ($entryTokens as $cToken) {
                if ($qToken === $cToken) {
                    $bestTokenScore = 1.0;
                    break;
                }

                if ($qAcronymNorm !== null && $this->isLatinAcronym($cToken) && $qAcronymNorm === $this->normalizeLatinAcronym($cToken)) {
                    $bestTokenScore = 1.0;
                    break;
                }

                if ($qIsNumber || is_numeric($cToken)) {
                    continue;
                }

                $cPhon = $this->toPhonetic($cToken);
                if ($qPhon === $cPhon && mb_strlen($qPhon) >= 3) {
                    $bestTokenScore = max($bestTokenScore, 0.92);
                    continue;
                }

                if (mb_strlen($qToken) >= 4 && mb_strlen($cToken) >= 4) {
                    if (str_starts_with($cToken, $qToken) || str_starts_with($qToken, $cToken)) {
                        $bestTokenScore = max($bestTokenScore, 0.78);
                        continue;
                    }
                }

                if (mb_strlen($qPhon) >= 4 && mb_strlen($cPhon) >= 4) {
                    similar_text($qPhon, $cPhon, $pct);
                    if ($pct >= 78.0) {
                        $bestTokenScore = max($bestTokenScore, ($pct / 100.0) * 0.95);
                    }
                }
            }

            $matchedWeight += $bestTokenScore;
        }

        $recall    = $matchedWeight / $qCount;
        $precision = min(1.0, $matchedWeight / $cCount);

        return ($recall * 76.0) + ($precision * 20.0);
    }

    /**
     * @param  array<int, string>  $queryCollapsed
     * @param  array<int, string>  $entryCollapsed
     * @param  array<int, string>  $queryVariants
     * @param  array<int, string>  $entryVariants
     */
    protected function computeCollapsedTokenScore(
        array $queryCollapsed,
        array $entryCollapsed,
        array $queryVariants,
        array $entryVariants
    ): float {
        $qCount = count($queryCollapsed);
        $cCount = count($entryCollapsed);
        if ($qCount === 0 || $cCount === 0) {
            return 0.0;
        }

        $expandedEntry = array_values(array_unique(array_merge($entryCollapsed, $entryVariants)));

        $best = $this->computeTokenScore($queryCollapsed, $expandedEntry);
        if (!empty($queryVariants)) {
            $normEntry = array_map(fn (string $t): string => $this->normalizeLatinAcronym($t), $expandedEntry);
            $matched   = 0.0;
            foreach ($queryCollapsed as $qToken) {
                $qNorm = $this->normalizeLatinAcronym($qToken);
                if (in_array($qNorm, $normEntry, true)) {
                    $matched += 1.0;
                }
            }
            foreach ($queryVariants as $v) {
                if (in_array($this->normalizeLatinAcronym($v), $normEntry, true)) {
                    $matched = min((float) $qCount, $matched + 1.0);
                    break;
                }
            }
            $recall    = $matched / $qCount;
            $precision = min(1.0, $matched / $cCount);
            $best      = max($best, ($recall * 76.0) + ($precision * 20.0));
        }

        return $best;
    }

    /**
     * تطبيع متقدم يناسب أسماء الأدوية ومستحضرات التجميل والإلكترونيات باللغتين العربية والإنجليزية.
     */
    public function normalizeForMatching(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        // تحويل الأرقام الهندية والفارسية إلى أرقام إنجليزية
        $text = strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        // إزالة التشكيل وتوحيد الحروف العربية
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $text);
        $text = str_replace(['أ', 'إ', 'آ', 'ٱ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ا', 'ي', 'ه'], $text);

        // فصل الأرقام الملتصقة بالوحدات (400ml -> 400 ml, 1g -> 1 g, 500مل -> 500 مل)
        $text = (string) preg_replace('/(\d+(?:\.\d+)?)([^\d\s.]+)/u', '$1 $2', $text);
        $text = (string) preg_replace('/([^\d\s.]+)(\d+(?:\.\d+)?)/u', '$1 $2', $text);

        // استبدال الرموز بمسافات
        $text = (string) preg_replace('/[^\p{L}\p{N}.]+/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if ($text === '') {
            return '';
        }

        $unitAliases = [
            'جرام' => 'g', 'غرام' => 'g', 'جم' => 'g', 'gm' => 'g', 'gr' => 'g', 'gram' => 'g', 'grams' => 'g',
            'كيلوجرام' => 'kg', 'كيلوغرام' => 'kg', 'كيلو' => 'kg', 'كجم' => 'kg', 'كغ' => 'kg', 'kgs' => 'kg',
            'ملليجرام' => 'mg', 'مليجرام' => 'mg', 'ملجم' => 'mg', 'مجم' => 'mg', 'ملغ' => 'mg', 'mgs' => 'mg',
            'مليلتر' => 'ml', 'مللتر' => 'ml', 'ملل' => 'ml', 'مل' => 'ml', 'mls' => 'ml',
            'لتر' => 'l', 'ltr' => 'l', 'liter' => 'l', 'litre' => 'l',
            'اقراص' => 'tab', 'قرص' => 'tab', 'حبوب' => 'tab', 'حبه' => 'tab', 'tabs' => 'tab', 'tablet' => 'tab', 'tablets' => 'tab',
            'كبسولات' => 'cap', 'كبسوله' => 'cap', 'caps' => 'cap', 'capsule' => 'cap', 'capsules' => 'cap',
            'شراب' => 'syrup', 'syr' => 'syrup',
        ];

        $tokens = [];
        foreach (explode(' ', $text) as $token) {
            $token = trim($token, '.');
            if ($token === '') {
                continue;
            }

            if (isset($unitAliases[$token])) {
                $tokens[] = $unitAliases[$token];
                continue;
            }

            // إزالة الـ التعريف من الكلمات العربية الطويلة فقط
            if (str_starts_with($token, 'ال') && mb_strlen($token) >= 5 && preg_match('/^\p{Arabic}+$/u', $token)) {
                $stripped = mb_substr($token, 2);
                $tokens[] = $unitAliases[$stripped] ?? $stripped;
                continue;
            }

            $tokens[] = $token;
        }

        return implode(' ', $tokens);
    }

    /**
     * @return array<int, string>
     */
    protected function tokenizeOrdered(string $normalized): array
    {
        if ($normalized === '') {
            return [];
        }

        return array_values(array_filter(explode(' ', $normalized), fn (string $t): bool => $t !== ''));
    }

    /**
     * استخراج الاختصارات اللاتينية من تسلسل كلمتين أو أكثر لأسماء الحروف الإنجليزية بالعربية.
     *
     * @param  array<int, string>  $orderedTokens
     * @return array{collapsed_norm: string, collapsed_tokens: array<int, string>, variants: array<int, string>}
     */
    protected function buildAcronymData(array $orderedTokens): array
    {
        $collapsed = [];
        $variants  = [];
        $count     = count($orderedTokens);
        $i         = 0;

        while ($i < $count) {
            if (!isset(self::ARABIC_LETTER_MAP[$orderedTokens[$i]])) {
                $collapsed[] = $orderedTokens[$i];
                $i++;
                continue;
            }

            $run = [];
            while ($i < $count && isset(self::ARABIC_LETTER_MAP[$orderedTokens[$i]])) {
                $run[] = $orderedTokens[$i];
                $i++;
            }

            // تجنّب تحويل حرف واحد معزول (مثل: "في" أو "ال" أو "ان") إلى حرف لاتيني
            if (count($run) < 2) {
                $collapsed[] = $run[0];
                continue;
            }

            $combos = [''];
            foreach ($run as $letterToken) {
                $options    = self::ARABIC_LETTER_MAP[$letterToken];
                $nextCombos = [];
                foreach ($combos as $prefix) {
                    foreach ($options as $ch) {
                        $nextCombos[] = $prefix . $ch;
                        if (count($nextCombos) >= 6) {
                            break 2;
                        }
                    }
                }
                $combos = $nextCombos;
            }

            $collapsed[] = $combos[0];
            foreach ($combos as $combo) {
                $variants[] = $combo;
            }
        }

        $collapsed = array_values($collapsed);
        $variants  = array_values(array_unique($variants));

        return [
            'collapsed_norm'   => implode(' ', $collapsed),
            'collapsed_tokens' => array_values(array_unique($collapsed)),
            'variants'         => $variants,
        ];
    }

    protected function isLatinAcronym(string $token): bool
    {
        return (bool) preg_match('/^[a-z]{2,6}$/', $token);
    }

    protected function normalizeLatinAcronym(string $token): string
    {
        return $this->isLatinAcronym($token)
            ? strtr($token, ['p' => 'b', 'v' => 'f', 'j' => 'g'])
            : $token;
    }

    protected function normalizeLatinAcronymsInText(string $text): string
    {
        $parts = array_map(
            fn (string $t): string => $this->normalizeLatinAcronym($t),
            $this->tokenizeOrdered($text)
        );

        return implode(' ', $parts);
    }

    /**
     * @param  array<int, string>  $tokens
     * @return array<int, string>
     */
    protected function extractNumbers(array $tokens): array
    {
        return array_values(array_filter($tokens, fn (string $t): bool => is_numeric($t)));
    }

    protected function normalizeBasicArabic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }

    protected function toPhonetic(string $normalized): string
    {
        return str_replace(
            ['غ', 'ق', 'ج', 'ؤ', 'ئ', 'ط', 'ذ', 'ظ', 'ص', 'ض'],
            ['ق', 'ق', 'ق', 'و', 'ي', 'ت', 'ز', 'ز', 'س', 'د'],
            $normalized
        );
    }
}
