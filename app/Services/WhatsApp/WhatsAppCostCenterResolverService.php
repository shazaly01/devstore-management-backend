<?php

namespace App\Services\WhatsApp;

use App\Models\CostCenter;
use App\Models\Store;
use Illuminate\Support\Collection;

class WhatsAppCostCenterResolverService
{
    protected const ALL_ALIASES = [
        'all',
        'الكل',
        'الجميع',
        'كافة الفروع',
        'كل الفروع',
        'جميع الفروع',
        'كافة المراكز',
        'كل المراكز',
        'جميع المراكز',
    ];

    /**
     * التحقق من وجود مراكز تكلفة طرفية نشطة في النظام.
     */
    public function hasCostCenters(): bool
    {
        return CostCenter::hasActiveLeafCenters();
    }

    /**
     * حل اسم أو كود مركز التكلفة (الفرع) إلى كائن CostCenter ومعرفاته الشجرية.
     *
     * @return array{cost_center: ?CostCenter, ids: array<int, int>, not_found: bool, query: ?string}
     */
    public function resolve(?string $rawQuery): array
    {
        $query = trim((string) $rawQuery);
        if ($query === '') {
            return [
                'cost_center' => null,
                'ids'         => [],
                'not_found'   => false,
                'query'       => null,
            ];
        }

        $normalized = $this->normalize($query);
        if (in_array($normalized, array_map([$this, 'normalize'], self::ALL_ALIASES), true)) {
            return [
                'cost_center' => null,
                'ids'         => [],
                'not_found'   => false,
                'query'       => null,
            ];
        }

        // إزالة بادئات شائعة مثل "فرع" أو "مركز تكلفة" أو "مركز" إن وُجدت
        $stripped = trim((string) preg_replace('/^(?:فرع|مركز\s+تكلفة|مركز\s+تكلفه|مركز)\s+/u', '', $query));
        $candidates = array_values(array_unique(array_filter([$query, $stripped])));

        if (!$this->hasCostCenters()) {
            return [
                'cost_center' => null,
                'ids'         => [],
                'not_found'   => true,
                'query'       => $stripped !== '' ? $stripped : $query,
            ];
        }

        $centers = CostCenter::query()
            ->active()
            ->orderBy('code')
            ->get(['id', 'parent_id', 'code', 'name']);

        // 1. تطابق تام بالكود أو الاسم المطبّع
        foreach ($candidates as $candidate) {
            $normCandidate = $this->normalize($candidate);
            $lowerCode     = mb_strtolower(trim($candidate), 'UTF-8');

            $exact = $centers->first(function (CostCenter $center) use ($normCandidate, $lowerCode): bool {
                return mb_strtolower((string) $center->code, 'UTF-8') === $lowerCode
                    || $this->normalize((string) $center->name) === $normCandidate;
            });

            if ($exact !== null) {
                return [
                    'cost_center' => $exact,
                    'ids'         => $exact->getSelfAndDescendantIds(),
                    'not_found'   => false,
                    'query'       => $candidate,
                ];
            }
        }

        // 2. تطابق جزئي بالاسم أو الكود
        foreach ($candidates as $candidate) {
            $normCandidate = $this->normalize($candidate);
            if ($normCandidate === '') {
                continue;
            }

            $partial = $centers->first(function (CostCenter $center) use ($normCandidate): bool {
                $normName = $this->normalize((string) $center->name);
                $normCode = $this->normalize((string) $center->code);

                return ($normName !== '' && (str_contains($normName, $normCandidate) || str_contains($normCandidate, $normName)))
                    || ($normCode !== '' && str_contains($normCode, $normCandidate));
            });

            if ($partial !== null) {
                return [
                    'cost_center' => $partial,
                    'ids'         => $partial->getSelfAndDescendantIds(),
                    'not_found'   => false,
                    'query'       => $candidate,
                ];
            }
        }

        return [
            'cost_center' => null,
            'ids'         => [],
            'not_found'   => true,
            'query'       => $stripped !== '' ? $stripped : $query,
        ];
    }

    /**
     * استخراج معرفات المخازن التابعة لمجموعة مراكز تكلفة.
     *
     * @param  array<int, int>  $costCenterIds
     * @return array<int, int>
     */
    public function resolveStoreIds(array $costCenterIds): array
    {
        if (empty($costCenterIds)) {
            return [];
        }

        return Store::query()
            ->whereIn('cost_center_id', $costCenterIds)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * جلب خريطة أسماء مراكز التكلفة النشطة للعرض والتجميع.
     *
     * @return Collection<int, string>
     */
    public function getActiveNamesMap(): Collection
    {
        return CostCenter::query()
            ->active()
            ->orderBy('code')
            ->pluck('name', 'id');
    }

    /**
     * رسالة موحدة عند عدم العثور على مركز تكلفة مطابق.
     */
    public function notFoundMessage(string $query): string
    {
        if (!$this->hasCostCenters()) {
            return "ℹ️ لا توجد مراكز تكلفة (فروع) مفعّلة في النظام حالياً.\nأرسل استعلامك مباشرة بدون تحديد فرع.";
        }

        $names = CostCenter::query()
            ->active()
            ->orderBy('code')
            ->limit(6)
            ->pluck('name')
            ->all();

        $msg = "⚠️ لم يتم العثور على مركز تكلفة يطابق: \"{$query}\"";
        if (!empty($names)) {
            $msg .= "\nالمتاح: " . implode('، ', $names);
        }

        return $msg;
    }

    protected function normalize(string $text): string
    {
        $text = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $text);
        $text = mb_strtolower(trim((string) $text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ٱ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }
}
