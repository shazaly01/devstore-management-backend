<?php

namespace App\Console\Commands;

use App\Models\CostCenter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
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
        {--center= : معرف مركز التكلفة الذي تُنسب إليه السجلات القديمة الفارغة (الفرع الأصلي)}
        {--dry-run : عرض أعداد السجلات المتأثرة فقط دون حفظ أي تعديل}
        {--force : التنفيذ دون طلب تأكيد تفاعلي}';

    /**
     * وصف الأمر البرمجي
     *
     * @var string
     */
    protected $description = 'نسب الفواتير والسندات وأسطر القيود القديمة (التي سبقت تفعيل مراكز التكلفة) إلى الفرع الأصلي مرة واحدة';

    /**
     * الجداول التي تحمل عمود cost_center_id وتحتاج لنسب سجلاتها القديمة
     *
     * @var array<int, string>
     */
    private const TARGET_TABLES = [
        'sales',
        'purchases',
        'vouchers',
        'journal_entry_lines',
    ];

    /**
     * تنفيذ الأمر البرمجي
     */
    public function handle(): int
    {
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

        $tables = array_values(array_filter(
            self::TARGET_TABLES,
            fn (string $table) => Schema::hasTable($table) && Schema::hasColumn($table, 'cost_center_id')
        ));

        $rows = [];
        $totalAffected = 0;
        foreach ($tables as $table) {
            $count = DB::table($table)->whereNull('cost_center_id')->count();
            $rows[] = [$table, $count];
            $totalAffected += $count;
        }

        $this->info("المركز المستهدف: [{$costCenter->id}] {$costCenter->code} - {$costCenter->name}");
        $this->table(['الجدول', 'سجلات بدون مركز تكلفة'], $rows);

        if ($totalAffected === 0) {
            $this->info('لا توجد سجلات فارغة؛ لا يوجد ما يُنسب.');
            return Command::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->warn('وضع المعاينة (--dry-run): لم يُحفظ أي تعديل.');
            return Command::SUCCESS;
        }

        if (!$this->option('force') && !$this->confirm("سيتم نسب {$totalAffected} سجل إلى ({$costCenter->name}). هل تريد المتابعة؟")) {
            $this->warn('تم إلغاء العملية.');
            return Command::SUCCESS;
        }

        try {
            $updated = DB::transaction(function () use ($tables, $centerId) {
                $result = [];
                foreach ($tables as $table) {
                    $result[] = [
                        $table,
                        DB::table($table)->whereNull('cost_center_id')->update(['cost_center_id' => $centerId]),
                    ];
                }
                return $result;
            });
        } catch (Throwable $e) {
            $this->error('فشلت العملية وتم التراجع عن جميع التعديلات: ' . $e->getMessage());
            return Command::FAILURE;
        }

        $this->table(['الجدول', 'سجلات تم تحديثها'], $updated);
        $this->info('تم نسب السجلات القديمة بنجاح.');

        return Command::SUCCESS;
    }
}
