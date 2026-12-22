<?php

namespace App\Console\Commands;

use App\Models\CostCenter;
use App\Models\Employee;
use App\Models\Store;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Throwable;

class BackfillLegacyCostCenters extends Command
{
    /**
     * اسم ومعاملات الأمر البرمجي
     *
     * @var string
     */
    protected $signature = 'cost-centers:backfill-legacy
        {--center= : معرف مركز التكلفة الافتراضي الذي تُنسب إليه السجلات القديمة (الفرع الأصلي)}
        {--dry-run : عرض خطة النسب وأعدادها فقط دون حفظ أي تعديل}
        {--force : التنفيذ دون طلب تأكيد تفاعلي}
        {--rollback= : مسار ملف السجل الناتج عن تنفيذ سابق لإعادة السجلات المعدّلة إلى NULL}';

    /**
     * وصف الأمر البرمجي
     *
     * @var string
     */
    protected $description = 'نسب الفواتير والسندات وأسطر القيود القديمة (السابقة لتفعيل مراكز التكلفة) إلى مراكزها الصحيحة مرة واحدة';

    /**
     * المستندات التي تحمل مركز تكلفة مباشرة وتُنسب فارغاتها للمركز الافتراضي
     *
     * @var array<int, string>
     */
    private const DOCUMENT_TABLES = ['sales', 'purchases', 'vouchers'];

    /**
     * المستندات المخزنية التي يُستنتج مركز قيدها من مركز مخزنها
     *
     * @var array<int, string>
     */
    private const STORE_DOCUMENT_TABLES = ['opening_stocks', 'stock_adjustments', 'material_consumptions'];

    /**
     * مجلد ملفات السجل المستخدمة في التراجع
     */
    private const LOG_DIRECTORY = 'app/cost-center-backfill';

    /**
     * تنفيذ الأمر البرمجي
     */
    public function handle(): int
    {
        if ($this->option('rollback')) {
            return $this->rollback((string) $this->option('rollback'));
        }

        $centerId = (int) $this->option('center');
        if ($centerId <= 0) {
            $this->error('يجب تحديد معرف مركز التكلفة عبر الخيار --center=ID');
            return Command::FAILURE;
        }

        $costCenter = CostCenter::find($centerId);
        if (!$costCenter) {
            $this->error("مركز التكلفة رقم {$centerId} غير موجود أو محذوف.");
            return Command::FAILURE;
        }

        if (!$costCenter->is_active) {
            $this->error("مركز التكلفة ({$costCenter->name}) غير مفعّل.");
            return Command::FAILURE;
        }

        if ($costCenter->hasChildren()) {
            $this->error("مركز التكلفة ({$costCenter->name}) مركز رئيسي له فروع؛ اختر مركزاً نهائياً.");
            return Command::FAILURE;
        }

        $this->info("المركز الافتراضي: [{$costCenter->id}] {$costCenter->code} - {$costCenter->name}");

        $plan = $this->buildPlan($centerId);
        $this->printPlan($plan);

        $total = array_sum(array_map('count', $plan['documents'])) + count($plan['line_ids']);
        if ($total === 0) {
            $this->info('لا توجد سجلات قديمة فارغة؛ لا يوجد ما يُنسب.');
            return Command::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->warn('وضع المعاينة (--dry-run): لم يُحفظ أي تعديل.');
            return Command::SUCCESS;
        }

        if (!$this->option('force') && !$this->confirm("سيتم نسب {$total} سجل وفق الخطة أعلاه. هل تريد المتابعة؟")) {
            $this->warn('تم إلغاء العملية.');
            return Command::SUCCESS;
        }

        try {
            $log = DB::transaction(fn () => $this->applyPlan($plan, $centerId));
        } catch (Throwable $e) {
            $this->error('فشلت العملية وتم التراجع عن جميع التعديلات: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $logPath = $this->writeLog($log);

        $this->info('تم نسب السجلات القديمة بنجاح.');
        $this->line("ملف السجل (للتراجع عند الحاجة): {$logPath}");
        $this->line("للتراجع: php artisan cost-centers:backfill-legacy --rollback=\"{$logPath}\"");

        return Command::SUCCESS;
    }

    /**
     * بناء خطة النسب كاملة دون أي كتابة في قاعدة البيانات
     *
     * @return array{documents: array<string, array<int, int>>, line_ids: array<int, int>, line_assignments: array<int, array<int, int>>, rules: array<string, int>, untouched_lines: int}
     */
    private function buildPlan(int $defaultCenterId): array
    {
        // 1. المستندات الفارغة: تُنسب كلها للمركز الافتراضي
        $documents = [];
        foreach (self::DOCUMENT_TABLES as $table) {
            $documents[$table] = $this->hasCostCenterColumn($table)
                ? DB::table($table)->whereNull('cost_center_id')->pluck('id')->map(fn ($id) => (int) $id)->all()
                : [];
        }

        // 2. القيود القديمة فقط: قيود لا يحمل أي سطر فيها مركز تكلفة
        //    (القيود الحديثة تترك أسطر العملاء والمخزون فارغة عن قصد ويُستنتج مركزها من بقية أسطر القيد)
        $centeredEntries = array_flip(
            DB::table('journal_entry_lines')
                ->whereNotNull('cost_center_id')
                ->distinct()
                ->pluck('journal_entry_id')
                ->map(fn ($id) => (int) $id)
                ->all()
        );

        $nullLines = DB::table('journal_entry_lines')
            ->whereNull('cost_center_id')
            ->select(['id', 'journal_entry_id', 'sub_ledger_type', 'sub_ledger_id'])
            ->get();

        $legacyLines = $nullLines->reject(fn ($line) => isset($centeredEntries[(int) $line->journal_entry_id]));

        $storeCenters = DB::table('stores')->pluck('cost_center_id', 'id')->all();
        $employeeCenters = Schema::hasTable('employees') && Schema::hasColumn('employees', 'cost_center_id')
            ? DB::table('employees')->pluck('cost_center_id', 'id')->all()
            : [];
        $storeTypes = [(new Store())->getMorphClass(), Store::class];
        $employeeTypes = [(new Employee())->getMorphClass(), Employee::class];

        // 3. مركز المستند المصدر لكل قيد (بعد اعتبار المستندات الفارغة منسوبة للافتراضي)
        $documentCenters = [];
        foreach (self::DOCUMENT_TABLES as $table) {
            if (!$this->hasCostCenterColumn($table) || !Schema::hasColumn($table, 'journal_entry_id')) {
                continue;
            }
            foreach (DB::table($table)->whereNotNull('journal_entry_id')->get(['journal_entry_id', 'cost_center_id']) as $row) {
                $documentCenters[(int) $row->journal_entry_id] = $row->cost_center_id
                    ? (int) $row->cost_center_id
                    : $defaultCenterId;
            }
        }
        foreach (self::STORE_DOCUMENT_TABLES as $table) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'journal_entry_id')) {
                continue;
            }
            foreach (DB::table($table)->whereNotNull('journal_entry_id')->get(['journal_entry_id', 'store_id']) as $row) {
                if (!empty($storeCenters[$row->store_id])) {
                    $documentCenters[(int) $row->journal_entry_id] = (int) $storeCenters[$row->store_id];
                }
            }
        }

        // 4. المركز المباشر للسطر من حسابه الفرعي (مخزن أو موظف)
        $directCenters = [];
        foreach ($legacyLines as $line) {
            if (in_array($line->sub_ledger_type, $storeTypes, true) && !empty($storeCenters[$line->sub_ledger_id])) {
                $directCenters[(int) $line->id] = (int) $storeCenters[$line->sub_ledger_id];
            } elseif (in_array($line->sub_ledger_type, $employeeTypes, true) && !empty($employeeCenters[$line->sub_ledger_id])) {
                $directCenters[(int) $line->id] = (int) $employeeCenters[$line->sub_ledger_id];
            }
        }

        // 5. مركز القيد: المستند المصدر، وإلا مركز وحيد من أسطره المباشرة، وإلا الافتراضي
        $entryCenters = [];
        foreach ($legacyLines->groupBy('journal_entry_id') as $entryId => $lines) {
            if (isset($documentCenters[(int) $entryId])) {
                $entryCenters[(int) $entryId] = [$documentCenters[(int) $entryId], 'المستند المصدر'];
                continue;
            }

            $distinct = $lines->map(fn ($line) => $directCenters[(int) $line->id] ?? null)->filter()->unique()->values();
            $entryCenters[(int) $entryId] = $distinct->count() === 1
                ? [(int) $distinct[0], 'بقية أسطر القيد']
                : [$defaultCenterId, 'الافتراضي'];
        }

        // 6. توزيع الأسطر النهائي
        $lineAssignments = [];
        $rules = [];
        foreach ($legacyLines as $line) {
            if (isset($directCenters[(int) $line->id])) {
                $centerId = $directCenters[(int) $line->id];
                $rule = 'مباشر (مخزن / موظف)';
            } else {
                [$centerId, $rule] = $entryCenters[(int) $line->journal_entry_id];
            }

            $lineAssignments[$centerId][] = (int) $line->id;
            $ruleKey = $rule . '|' . $centerId;
            $rules[$ruleKey] = ($rules[$ruleKey] ?? 0) + 1;
        }
        ksort($rules);

        return [
            'documents'        => $documents,
            'line_ids'         => $legacyLines->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'line_assignments' => $lineAssignments,
            'rules'            => $rules,
            'untouched_lines'  => $nullLines->count() - $legacyLines->count(),
        ];
    }

    /**
     * عرض الخطة في جداول مقروءة
     */
    private function printPlan(array $plan): void
    {
        $centerNames = CostCenter::withTrashed()->pluck('name', 'id')->all();

        $this->table(
            ['المستند', 'سجلات فارغة تُنسب للمركز الافتراضي'],
            collect($plan['documents'])->map(fn ($ids, $table) => [$table, count($ids)])->values()->all()
        );

        $this->table(
            ['قاعدة النسب (أسطر القيود القديمة)', 'المركز', 'عدد الأسطر'],
            collect($plan['rules'])->map(function ($count, $key) use ($centerNames) {
                [$rule, $centerId] = explode('|', $key);
                return [$rule, "[{$centerId}] " . ($centerNames[$centerId] ?? '?'), $count];
            })->values()->all()
        );

        $this->line('إجمالي أسطر القيود القديمة التي ستُنسب: ' . count($plan['line_ids']));
        $this->line("أسطر فارغة داخل قيود لها مركز (فارغة بالتصميم ولن تُلمس): {$plan['untouched_lines']}");
    }

    /**
     * تطبيق الخطة وإرجاع سجل دقيق بكل سجل تم تعديله ومركزه
     *
     * @return array<string, mixed>
     */
    private function applyPlan(array $plan, int $defaultCenterId): array
    {
        $log = [
            'executed_at'       => now()->toDateTimeString(),
            'database'          => DB::connection()->getDatabaseName(),
            'default_center_id' => $defaultCenterId,
            'documents'         => [],
            'journal_entry_lines' => [],
        ];

        foreach ($plan['documents'] as $table => $ids) {
            $log['documents'][$table] = [$defaultCenterId => []];
            foreach (array_chunk($ids, 1000) as $chunk) {
                $updated = DB::table($table)->whereIn('id', $chunk)->whereNull('cost_center_id')
                    ->update(['cost_center_id' => $defaultCenterId]);
                if ($updated !== count($chunk)) {
                    throw new \RuntimeException("تغيّرت بيانات جدول {$table} أثناء التنفيذ؛ أعد تشغيل المعاينة.");
                }
                array_push($log['documents'][$table][$defaultCenterId], ...$chunk);
            }
        }

        foreach ($plan['line_assignments'] as $centerId => $ids) {
            $log['journal_entry_lines'][$centerId] = [];
            foreach (array_chunk($ids, 1000) as $chunk) {
                $updated = DB::table('journal_entry_lines')->whereIn('id', $chunk)->whereNull('cost_center_id')
                    ->update(['cost_center_id' => $centerId]);
                if ($updated !== count($chunk)) {
                    throw new \RuntimeException('تغيّرت أسطر القيود أثناء التنفيذ؛ أعد تشغيل المعاينة.');
                }
                array_push($log['journal_entry_lines'][$centerId], ...$chunk);
            }
        }

        return $log;
    }

    /**
     * حفظ سجل التنفيذ في ملف JSON لاستخدامه في التراجع
     */
    private function writeLog(array $log): string
    {
        $directory = storage_path(self::LOG_DIRECTORY);
        File::ensureDirectoryExists($directory);

        $path = $directory . DIRECTORY_SEPARATOR . 'backfill-' . now()->format('Ymd_His') . '.json';
        File::put($path, json_encode($log, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return $path;
    }

    /**
     * إعادة السجلات المعدّلة إلى NULL من ملف السجل
     * (لا يُعاد إلا السجل الذي ما زال يحمل نفس المركز الذي وضعه الأمر حتى لا تُمحى تعديلات لاحقة)
     */
    private function rollback(string $path): int
    {
        if (!File::exists($path)) {
            $this->error("ملف السجل غير موجود: {$path}");
            return Command::FAILURE;
        }

        $log = json_decode(File::get($path), true);
        if (!is_array($log) || !isset($log['documents'], $log['journal_entry_lines'])) {
            $this->error('ملف السجل غير صالح.');
            return Command::FAILURE;
        }

        if (($log['database'] ?? null) !== DB::connection()->getDatabaseName()) {
            $this->error("ملف السجل يخص قاعدة البيانات ({$log['database']}) وليس القاعدة الحالية.");
            return Command::FAILURE;
        }

        $groups = [];
        foreach ($log['documents'] as $table => $byCenter) {
            foreach ($byCenter as $centerId => $ids) {
                $groups[] = [$table, (int) $centerId, $ids];
            }
        }
        foreach ($log['journal_entry_lines'] as $centerId => $ids) {
            $groups[] = ['journal_entry_lines', (int) $centerId, $ids];
        }

        $expected = array_sum(array_map(fn ($group) => count($group[2]), $groups));
        $this->info("سيتم إرجاع {$expected} سجل إلى NULL (تنفيذ {$log['executed_at']}).");

        if (!$this->option('force') && !$this->confirm('هل تريد المتابعة في التراجع؟')) {
            $this->warn('تم إلغاء التراجع.');
            return Command::SUCCESS;
        }

        try {
            $summary = DB::transaction(function () use ($groups) {
                $summary = [];
                foreach ($groups as [$table, $centerId, $ids]) {
                    $restored = 0;
                    foreach (array_chunk($ids, 1000) as $chunk) {
                        $restored += DB::table($table)->whereIn('id', $chunk)->where('cost_center_id', $centerId)
                            ->update(['cost_center_id' => null]);
                    }
                    $summary[$table] = ($summary[$table] ?? 0) + $restored;
                }
                return $summary;
            });
        } catch (Throwable $e) {
            $this->error('فشل التراجع ولم يُحفظ أي تعديل: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $this->table(['الجدول', 'سجلات أُرجعت إلى NULL'], collect($summary)->map(fn ($c, $t) => [$t, $c])->values()->all());

        $restoredTotal = array_sum($summary);
        if ($restoredTotal !== $expected) {
            $this->warn("تم إرجاع {$restoredTotal} من {$expected}؛ السجلات الباقية عُدّل مركزها لاحقاً فلم تُلمس.");
        }

        $this->info('تم التراجع بنجاح.');

        return Command::SUCCESS;
    }

    /**
     * التحقق من وجود الجدول وعمود مركز التكلفة فيه
     */
    private function hasCostCenterColumn(string $table): bool
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, 'cost_center_id');
    }
}
