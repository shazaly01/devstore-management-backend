<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CostCenter;
use App\Models\FiscalYear;
use App\Models\Sequence;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class SequenceService
{
    /**
     * القوالب الافتراضية المعتمدة للمستندات المالية والتجارية الأساسية.
     *
     * @var array<string, array{format: string, reset_frequency: string, table: string, column: string}>
     */
    public const DEFAULT_TEMPLATES = [
        Sequence::MODEL_SALES_INVOICE => [
            'format'          => '{PREFIX}-INV-{Y}-{00000}',
            'reset_frequency' => Sequence::RESET_YEARLY,
            'table'           => 'sales',
            'column'          => 'invoice_number',
        ],
        Sequence::MODEL_SALES_RETURN => [
            'format'          => '{PREFIX}-SR-{Y}-{00000}',
            'reset_frequency' => Sequence::RESET_YEARLY,
            'table'           => 'sales',
            'column'          => 'invoice_number',
        ],
        Sequence::MODEL_PURCHASE_INVOICE => [
            'format'          => '{PREFIX}-PUR-{Y}-{00000}',
            'reset_frequency' => Sequence::RESET_YEARLY,
            'table'           => 'purchases',
            'column'          => 'invoice_number',
        ],
        Sequence::MODEL_PURCHASE_RETURN => [
            'format'          => '{PREFIX}-PR-{Y}-{00000}',
            'reset_frequency' => Sequence::RESET_YEARLY,
            'table'           => 'purchases',
            'column'          => 'invoice_number',
        ],
        Sequence::MODEL_VOUCHER_PAYMENT => [
            'format'          => '{PREFIX}-PAY-{Y}-{00000}',
            'reset_frequency' => Sequence::RESET_YEARLY,
            'table'           => 'vouchers',
            'column'          => 'voucher_number',
        ],
        Sequence::MODEL_VOUCHER_RECEIPT => [
            'format'          => '{PREFIX}-REC-{Y}-{00000}',
            'reset_frequency' => Sequence::RESET_YEARLY,
            'table'           => 'vouchers',
            'column'          => 'voucher_number',
        ],
        Sequence::MODEL_JOURNAL_ENTRY => [
            'format'          => 'JE-{Y}-{00000}',
            'reset_frequency' => Sequence::RESET_YEARLY,
            'table'           => 'journal_entries',
            'column'          => 'entry_number',
        ],
        Sequence::MODEL_STOCK_TRANSFER => [
            'format'          => '{PREFIX}-TRF-{Y}-{00000}',
            'reset_frequency' => Sequence::RESET_YEARLY,
            'table'           => 'stock_transfers',
            'column'          => 'transfer_number',
        ],
    ];

    /**
     * توليد الرقم التسلسلي التالي ورقمه العددي مع قفل الصف ومنع التضارب التزامني.
     *
     * @return array{number: string, sequence: int}
     */
    public function generate(
        string $documentCode,
        ?int $costCenterId = null,
        string|DateTimeInterface|null $date = null,
        ?string $prefix = null
    ): array {
        $template = $this->getTemplate($documentCode);

        return DB::transaction(function () use ($documentCode, $template, $costCenterId, $date, $prefix) {
            $targetDate = $this->parseDate($date);
            $resolvedPrefix = $this->resolvePrefix($costCenterId, $prefix);
            $period = $this->resolvePeriod($template['reset_frequency'], $targetDate);
            $scopeKey = $this->buildScopeKey($documentCode, $costCenterId, $period['period_key']);

            $sequenceRow = DB::table('sequences')
                ->where('scope_key', $scopeKey)
                ->lockForUpdate()
                ->first();

            if (! $sequenceRow) {
                $initialNextValue = $this->resolveInitialNextValue(
                    $documentCode,
                    $template['format'],
                    $resolvedPrefix,
                    $targetDate,
                    $period['period_year']
                );

                $now = Carbon::now();

                DB::table('sequences')->insertOrIgnore([
                    'model'           => $documentCode,
                    'cost_center_id'  => $costCenterId,
                    'fiscal_year_id'  => $period['fiscal_year_id'],
                    'period_year'     => $period['period_year'],
                    'period_month'    => $period['period_month'],
                    'scope_key'       => $scopeKey,
                    'format'          => $template['format'],
                    'reset_frequency' => $template['reset_frequency'],
                    'next_value'      => $initialNextValue,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ]);

                $sequenceRow = DB::table('sequences')
                    ->where('scope_key', $scopeKey)
                    ->lockForUpdate()
                    ->first();
            }

            $format = (string) ($sequenceRow->format ?? $template['format']);
            $nextValue = max(1, (int) ($sequenceRow->next_value ?? 1));

            $formattedNumber = $this->formatNumber(
                $format,
                $nextValue,
                $resolvedPrefix,
                $targetDate,
                $period['period_year']
            );

            // حماية إضافية تمنع Duplicate Entry حتى لو وُجد سجل سابق مطابق يدوياً أو من فترة انتقالية
            while ($this->numberExistsInTable($documentCode, $formattedNumber)) {
                $nextValue++;
                $formattedNumber = $this->formatNumber(
                    $format,
                    $nextValue,
                    $resolvedPrefix,
                    $targetDate,
                    $period['period_year']
                );
            }

            DB::table('sequences')
                ->where('id', $sequenceRow->id)
                ->update([
                    'next_value' => $nextValue + 1,
                    'deleted_at' => null,
                    'updated_at' => Carbon::now(),
                ]);

            return [
                'number'   => $formattedNumber,
                'sequence' => $nextValue,
            ];
        });
    }

    /**
     * اختصار لإرجاع الرقم التسلسلي المنسق فقط.
     */
    public function generateNumber(
        string $documentCode,
        ?int $costCenterId = null,
        string|DateTimeInterface|null $date = null,
        ?string $prefix = null
    ): string {
        return $this->generate($documentCode, $costCenterId, $date, $prefix)['number'];
    }

    /**
     * تهيئة ومزامنة التسلسلات الافتراضية العامة (تُستخدم من SequenceSeeder بأمان تام).
     */
    public function syncDefaultSequences(?Carbon $referenceDate = null): void
    {
        $targetDate = $referenceDate ?? Carbon::now();
        $now = Carbon::now();

        foreach (self::DEFAULT_TEMPLATES as $documentCode => $template) {
            $period = $this->resolvePeriod($template['reset_frequency'], $targetDate);
            $scopeKey = $this->buildScopeKey($documentCode, null, $period['period_key']);

            $resolvedNextValue = $this->resolveInitialNextValue(
                $documentCode,
                $template['format'],
                null,
                $targetDate,
                $period['period_year']
            );

            $existing = DB::table('sequences')
                ->where('scope_key', $scopeKey)
                ->first();

            if (! $existing) {
                DB::table('sequences')->insertOrIgnore([
                    'model'           => $documentCode,
                    'cost_center_id'  => null,
                    'fiscal_year_id'  => $period['fiscal_year_id'],
                    'period_year'     => $period['period_year'],
                    'period_month'    => $period['period_month'],
                    'scope_key'       => $scopeKey,
                    'format'          => $template['format'],
                    'reset_frequency' => $template['reset_frequency'],
                    'next_value'      => $resolvedNextValue,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ]);

                continue;
            }

            $updateData = [
                'deleted_at' => null,
                'updated_at' => $now,
            ];

            if ($resolvedNextValue > (int) $existing->next_value) {
                $updateData['next_value'] = $resolvedNextValue;
            }

            DB::table('sequences')
                ->where('id', $existing->id)
                ->update($updateData);
        }
    }

    /**
     * استرجاع تعريف القالب الافتراضي لكود المستند.
     *
     * @return array{format: string, reset_frequency: string, table: string, column: string}
     */
    protected function getTemplate(string $documentCode): array
    {
        if (! isset(self::DEFAULT_TEMPLATES[$documentCode])) {
            throw new InvalidArgumentException("لم يتم ضبط إعدادات التسلسل للمستند: {$documentCode}");
        }

        return self::DEFAULT_TEMPLATES[$documentCode];
    }

    /**
     * تحويل التاريخ الممرر إلى كائن Carbon بأمان (يدعم النص أو Carbon أو null).
     */
    protected function parseDate(string|DateTimeInterface|null $date): Carbon
    {
        if ($date instanceof Carbon) {
            return $date->copy();
        }

        if ($date instanceof DateTimeInterface) {
            return Carbon::instance($date);
        }

        if (is_string($date) && trim($date) !== '') {
            return Carbon::parse($date);
        }

        return Carbon::now();
    }

    /**
     * استنتاج البادئة من النص الممرر أو من كود مركز التكلفة تلقائياً.
     */
    protected function resolvePrefix(?int $costCenterId, ?string $prefix): ?string
    {
        $raw = $prefix;

        if (($raw === null || trim($raw) === '') && $costCenterId !== null) {
            $raw = CostCenter::withTrashed()->whereKey($costCenterId)->value('code');
        }

        if ($raw === null) {
            return null;
        }

        $clean = trim((string) $raw);
        if ($clean === '') {
            return null;
        }

        $clean = preg_replace('/\s+/', '-', $clean) ?? $clean;

        return mb_strtoupper($clean, 'UTF-8');
    }

    /**
     * تحديد الفترة الزمنية للتصفير:
     * - عند وجود سنوات مالية في النظام: يربط التصفير السنوي بـ fiscal_year_id ويعتمد سنة بداية السنة المالية.
     * - عند عدم وجود سنوات مالية (العملاء القدامى): يتراجع تلقائياً للسنة الميلادية من تاريخ المستند.
     *
     * @return array{fiscal_year_id: int|null, period_year: int|null, period_month: int|null, period_key: string}
     */
    protected function resolvePeriod(string $resetFrequency, Carbon $targetDate): array
    {
        if ($resetFrequency === Sequence::RESET_NEVER) {
            return [
                'fiscal_year_id' => null,
                'period_year'    => null,
                'period_month'   => null,
                'period_key'     => 'all',
            ];
        }

        if ($resetFrequency === Sequence::RESET_MONTHLY) {
            return [
                'fiscal_year_id' => null,
                'period_year'    => (int) $targetDate->year,
                'period_month'   => (int) $targetDate->month,
                'period_key'     => $targetDate->format('Y-m'),
            ];
        }

        // التصفير السنوي: ربط بالسنة المالية إن وُجدت، وإلا السنة الميلادية
        if (Schema::hasTable('fiscal_years') && FiscalYear::exists()) {
            $fiscalYear = FiscalYear::containingDate($targetDate->toDateString())->first();

            if ($fiscalYear) {
                $fyYear = (int) $fiscalYear->start_date->year;

                return [
                    'fiscal_year_id' => (int) $fiscalYear->id,
                    'period_year'    => $fyYear,
                    'period_month'   => null,
                    'period_key'     => 'FY-' . $fiscalYear->id,
                ];
            }
        }

        $calendarYear = (int) $targetDate->year;

        return [
            'fiscal_year_id' => null,
            'period_year'    => $calendarYear,
            'period_month'   => null,
            'period_key'     => (string) $calendarYear,
        ];
    }

    /**
     * بناء مفتاح النطاق الفريد (يضمن عدم تكرار الصفوف حتى عندما يكون cost_center_id فارغاً في MySQL).
     */
    protected function buildScopeKey(string $documentCode, ?int $costCenterId, string $periodKey): string
    {
        $ccPart = $costCenterId !== null ? "cc_{$costCenterId}" : 'global';

        return "{$documentCode}:{$ccPart}:{$periodKey}";
    }

    /**
     * معالجة القالب وبناء الرقم النهائي المنسق.
     */
    protected function formatNumber(
        string $format,
        int $value,
        ?string $prefix,
        Carbon $targetDate,
        ?int $periodYear
    ): string {
        $result = $this->applyStaticPlaceholders($format, $prefix, $targetDate, $periodYear);

        $formatted = preg_replace_callback('/\{(0+)\}/', function (array $matches) use ($value): string {
            $length = strlen($matches[1]);

            return str_pad((string) $value, $length, '0', STR_PAD_LEFT);
        }, $result);

        return $formatted ?? $result;
    }

    /**
     * استبدال البادئة ومتغيرات الوقت قبل استبدال العداد الرقمي.
     */
    protected function applyStaticPlaceholders(
        string $format,
        ?string $prefix,
        Carbon $targetDate,
        ?int $periodYear
    ): string {
        $result = $format;

        if ($prefix !== null && $prefix !== '') {
            if (str_contains($result, '{PREFIX}')) {
                $result = str_replace('{PREFIX}', $prefix, $result);
            } else {
                $result = $prefix . '-' . $result;
            }
        } else {
            $result = str_replace(['{PREFIX}-', '{PREFIX}'], '', $result);
        }

        $displayYear = $periodYear ?? (int) $targetDate->year;
        $shortYear = substr((string) $displayYear, -2);
        $month = $targetDate->format('m');

        $result = str_replace('{YM}', $shortYear . $month, $result);
        $result = str_replace('{Y}', (string) $displayYear, $result);
        $result = str_replace('{y}', $shortYear, $result);
        $result = str_replace('{m}', $month, $result);

        return $result;
    }

    /**
     * فحص السجلات القائمة بنفس البادئة (بأسلوب متوافق تماماً مع MySQL و SQLite)
     * لتحديد القيمة الابتدائية الشاغرة ومنع Duplicate Entry عند الترقية أو تفعيل سنة مالية وسط العام.
     */
    protected function resolveInitialNextValue(
        string $documentCode,
        string $format,
        ?string $prefix,
        Carbon $targetDate,
        ?int $periodYear
    ): int {
        $template = $this->getTemplate($documentCode);
        $table = $template['table'];
        $column = $template['column'];

        if (! Schema::hasTable($table)) {
            return 1;
        }

        $templateWithStatic = $this->applyStaticPlaceholders($format, $prefix, $targetDate, $periodYear);
        if (! preg_match('/^(.*?)\{(0+)\}(.*)$/', $templateWithStatic, $parts)) {
            return 1;
        }

        $before = $parts[1];
        $after = $parts[3];

        $pattern = '/^' . preg_quote($before, '/') . '(\d+)' . preg_quote($after, '/') . '(?:_deleted_\d+)?$/';
        $likePattern = $before . '%' . $after . '%';

        $maxVal = 0;

        $existingValues = DB::table($table)
            ->where($column, 'like', $likePattern)
            ->pluck($column);

        foreach ($existingValues as $rawNumber) {
            if (is_string($rawNumber) && preg_match($pattern, $rawNumber, $m)) {
                $num = (int) $m[1];
                if ($num > $maxVal) {
                    $maxVal = $num;
                }
            }
        }

        return $maxVal + 1;
    }

    /**
     * التحقق السريع على الفهرس الفريد من عدم وجود الرقم مسبقاً في الجدول المستهدف.
     */
    protected function numberExistsInTable(string $documentCode, string $formattedNumber): bool
    {
        $template = $this->getTemplate($documentCode);
        $table = $template['table'];
        $column = $template['column'];

        if (! Schema::hasTable($table)) {
            return false;
        }

        return DB::table($table)
            ->where($column, $formattedNumber)
            ->exists();
    }
}
