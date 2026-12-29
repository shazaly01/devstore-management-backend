<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Models\Setting;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\FinancialStructureSeeder;
use Database\Seeders\PriceListSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class SystemResetService
{
    public const MODE_TRANSACTIONS_ONLY = 'transactions_only';
    public const MODE_FULL = 'full';

    public const CONFIRMATION_PHRASES = [
        self::MODE_TRANSACTIONS_ONLY => 'RESET-TRANSACTIONS',
        self::MODE_FULL              => 'RESET-ALL-SYSTEM',
    ];

    /**
     * جداول الحركات والعمليات مرتبة بدقة من الأبناء إلى الآباء
     * لضمان الحذف الآمن داخل Transaction دون تعطيل FOREIGN_KEY_CHECKS.
     *
     * @var array<string, string>
     */
    private const TRANSACTION_TABLES = [
        'sale_item_batches'           => 'تخصيصات تشغيلات المبيعات',
        'sale_installment_payments'   => 'مدفوعات أقساط المبيعات',
        'sale_installments'           => 'أقساط المبيعات',
        'sale_items'                  => 'بنود فواتير المبيعات',
        'sales'                       => 'فواتير المبيعات والمرتجعات',
        'purchase_items'              => 'بنود فواتير المشتريات',
        'purchases'                   => 'فواتير المشتريات والمرتجعات',
        'stock_transfer_item_batches' => 'تشغيلات التحويلات المخزنية',
        'stock_transfer_items'        => 'بنود التحويلات المخزنية',
        'stock_transfers'             => 'التحويلات بين المخازن',
        'stock_adjustment_items'      => 'بنود التسويات الجردية',
        'stock_adjustments'           => 'التسويات الجردية',
        'opening_stock_items'         => 'بنود بضاعة أول المدة',
        'opening_stocks'              => 'مستندات بضاعة أول المدة',
        'item_disassembly_items'      => 'بنود تفكيك الأصناف',
        'item_disassemblies'          => 'عمليات تفكيك الأصناف',
        'material_consumptions'       => 'استهلاك المواد الخام',
        'item_movements'              => 'دفتر حركات المخزون',
        'item_batches'                => 'تشغيلات وتواريخ صلاحية الأصناف',
        'payroll_run_lines'           => 'أسطر ترحيلات الرواتب',
        'payroll_runs'                => 'ترحيلات الرواتب الشهرية',
        'vouchers'                    => 'سندات الصرف والقبض',
        'journal_entry_lines'         => 'سطور القيود اليومية',
        'journal_entries'             => 'القيود اليومية',
        'item_price_histories'        => 'تفاصيل سجل تغيير الأسعار',
        'item_price_history_mains'    => 'دفعات تغيير الأسعار',
        'exchange_rates'              => 'أسعار الصرف المسجلة',
        'messages'                    => 'سجل الرسائل',
        'sequences'                   => 'تسلسلات الترقيم',
        'jobs'                        => 'المهام المعلقة في الطابور',
        'job_batches'                 => 'دفعات المهام',
        'failed_jobs'                 => 'المهام الفاشلة',
    ];

    /**
     * جداول البيانات الأساسية الإضافية التي تُحذف فقط في وضع التصفير الكامل (مرتبة من الأبناء إلى الآباء).
     *
     * @var array<string, string>
     */
    private const FULL_ONLY_TABLES = [
        'item_stocks'          => 'الأرصدة المخزنية وحدود إعادة الطلب',
        'item_components'      => 'مكونات الأصناف التجميعية',
        'item_barcodes'        => 'باركودات الأصناف',
        'item_unit_prices'     => 'أسعار وحدات الأصناف',
        'item_units'           => 'وحدات الأصناف',
        'items'                => 'دليل الأصناف والخدمات',
        'categories'           => 'مجموعات الأصناف',
        'units'                => 'وحدات القياس',
        'customers'            => 'العملاء',
        'suppliers'            => 'الموردون',
        'employees'            => 'الموظفون',
        'sales_representatives' => 'مناديب المبيعات',
        'treasuries'           => 'الخزائن المالية',
        'banks'                => 'الحسابات البنكية',
        'expenses'             => 'بنود المصروفات',
        'stores'               => 'المخازن والمستودعات',
        'cost_centers'         => 'مراكز التكلفة',
        'fiscal_years'         => 'السنوات المالية',
        'price_lists'          => 'قوائم الأسعار (سيُعاد إنشاء الافتراضيتين A و B)',
    ];

    /**
     * الجداول الأساسية التي تُصفَّر أرصدتها المالية في وضع إبقاء البيانات الأساسية.
     *
     * @var array<string, string>
     */
    private const BALANCE_RESET_TABLES = [
        'accounts'              => 'أرصدة شجرة الحسابات',
        'treasuries'            => 'أرصدة الخزائن المالية',
        'banks'                 => 'أرصدة الحسابات البنكية',
        'customers'             => 'أرصدة العملاء',
        'suppliers'             => 'أرصدة الموردين',
        'expenses'              => 'أرصدة بنود المصروفات',
        'stores'                => 'أرصدة المخازن',
        'employees'             => 'أرصدة الموظفين',
        'sales_representatives' => 'أرصدة مناديب المبيعات',
        'users'                 => 'أرصدة المستخدمين',
    ];

    /**
     * قائمة العناصر المحمية دائماً في كلا الوضعين لعرضها في المعاينة.
     *
     * @var array<int, string>
     */
    private const PROTECTED_ENTITIES = [
        'تراخيص النظام (system_licenses)',
        'الأدوار والصلاحيات (roles / permissions)',
        'إعدادات المنشأة والشعار (settings)',
        'العملات الأساسية (currencies)',
        'إعدادات بوابة الواتساب',
        'الحسابات السيادية الـ 36 (is_system = true)',
        'حساب النظام الآلي (system_core) والمستخدم المنفّذ',
    ];

    public function __construct(
        protected OnlineBackupService $backupService,
        protected SequenceService $sequenceService
    ) {}

    /**
     * معاينة أثر التصفير وإرجاع أعداد السجلات التي ستُحذف أو تُصفَّر دون تعديل قاعدة البيانات.
     *
     * @return array<string, mixed>
     */
    public function preview(string $mode, ?User $actor = null): array
    {
        $this->assertValidMode($mode);

        $willDelete = [];
        $totalToDelete = 0;

        foreach (self::TRANSACTION_TABLES as $table => $label) {
            $count = DB::table($table)->count();
            $willDelete[] = [
                'table' => $table,
                'label' => $label,
                'count' => $count,
            ];
            $totalToDelete += $count;
        }

        $willReset = [];
        $totalToReset = 0;

        if ($mode === self::MODE_TRANSACTIONS_ONLY) {
            $itemStocksCount = DB::table('item_stocks')->count();
            $willReset[] = [
                'table' => 'item_stocks',
                'label' => 'تصفير الكميات المخزنية مع إبقاء حدود إعادة الطلب',
                'count' => $itemStocksCount,
            ];
            $totalToReset += $itemStocksCount;

            $fiscalYearsCount = DB::table('fiscal_years')->count();
            $willReset[] = [
                'table' => 'fiscal_years',
                'label' => 'إعادة فتح السنوات المالية وتصفير بيانات الإقفال',
                'count' => $fiscalYearsCount,
            ];
            $totalToReset += $fiscalYearsCount;

            foreach (self::BALANCE_RESET_TABLES as $table => $label) {
                $count = DB::table($table)->count();
                $willReset[] = [
                    'table' => $table,
                    'label' => $label,
                    'count' => $count,
                ];
                $totalToReset += $count;
            }
        } else {
            foreach (self::FULL_ONLY_TABLES as $table => $label) {
                $count = DB::table($table)->count();
                $willDelete[] = [
                    'table' => $table,
                    'label' => $label,
                    'count' => $count,
                ];
                $totalToDelete += $count;
            }

            $nonSystemAccountsCount = DB::table('accounts')->where('is_system', false)->count();
            $willDelete[] = [
                'table' => 'accounts',
                'label' => 'الحسابات المضافة غير السيادية',
                'count' => $nonSystemAccountsCount,
            ];
            $totalToDelete += $nonSystemAccountsCount;

            $systemCoreId = $this->resolveSystemCoreUserId();
            $deletableUsersQuery = DB::table('users');
            $actorId = $actor?->id ?? Auth::id();
            $keptIds = array_values(array_filter([$systemCoreId, $actorId]));
            if (! empty($keptIds)) {
                $deletableUsersQuery->whereNotIn('id', $keptIds);
            }
            $deletableUsersCount = $deletableUsersQuery->count();
            $willDelete[] = [
                'table' => 'users',
                'label' => 'المستخدمون (مع إبقاء system_core والمستخدم المنفّذ)',
                'count' => $deletableUsersCount,
            ];
            $totalToDelete += $deletableUsersCount;

            $systemAccountsCount = DB::table('accounts')->where('is_system', true)->count();
            $willReset[] = [
                'table' => 'accounts',
                'label' => 'تصفير أرصدة الحسابات السيادية وإعادة التحقق من هيكلها',
                'count' => $systemAccountsCount,
            ];
            $totalToReset += $systemAccountsCount;
        }

        return [
            'mode'                => $mode,
            'confirmation_phrase' => self::CONFIRMATION_PHRASES[$mode],
            'summary'             => [
                'total_records_to_delete' => $totalToDelete,
                'total_records_to_reset'  => $totalToReset,
            ],
            'will_delete'         => $willDelete,
            'will_reset'          => $willReset,
            'protected'           => self::PROTECTED_ENTITIES,
        ];
    }

    /**
     * تنفيذ التصفير الآمن: قفل تزامن -> نسخة احتياطية إجبارية -> حذف ذري داخل Transaction -> إعادة تهيئة -> تنظيف الكاش.
     *
     * @return array<string, mixed>
     */
    public function execute(string $mode, User $actor, ?string $ipAddress = null): array
    {
        $this->assertValidMode($mode);

        $lock = Cache::lock('system_reset_lock', 300);

        if (! $lock->get()) {
            throw new ConflictHttpException('توجد عملية تصفير أخرى قيد التنفيذ حالياً، يرجى الانتظار.');
        }

        try {
            // 1. أخذ نسخة احتياطية إجبارية قبل لمس أي جدول؛ يتوقف التصفير فوراً عند فشلها
            $backupResult = $this->createMandatoryBackup($mode, $actor, $ipAddress);
            $backupFile = (string) ($backupResult['filename'] ?? '');

            $deletedByTable = [];
            $resetByTable = [];

            // 2. التنفيذ الذري الكامل باستخدام DELETE بترتيب الأبناء -> الآباء دون تعطيل القيود المرجعية
            DB::transaction(function () use ($mode, $actor, &$deletedByTable, &$resetByTable): void {
                $this->nullifyTransactionalCircularReferences($mode);

                foreach (array_keys(self::TRANSACTION_TABLES) as $table) {
                    $deletedByTable[$table] = DB::table($table)->delete();
                }

                if ($mode === self::MODE_TRANSACTIONS_ONLY) {
                    $resetByTable['item_stocks'] = DB::table('item_stocks')->update([
                        'current_quantity' => 0,
                        'updated_at'       => now(),
                    ]);

                    foreach (array_keys(self::BALANCE_RESET_TABLES) as $table) {
                        $resetByTable[$table] = DB::table($table)->update([
                            'opening_balance' => 0.00,
                            'current_balance' => 0.00,
                            'updated_at'      => now(),
                        ]);
                    }
                } else {
                    $this->executeFullMasterWipe($actor, $deletedByTable, $resetByTable);
                }

                // 3. إلغاء جلسات وتوكنات المستخدمين الآخرين مع الإبقاء على توكن المنفّذ الحالي
                $deletedByTable['personal_access_tokens'] = $this->revokeOtherUserTokens($actor);
                $deletedByTable['sessions'] = DB::table('sessions')->delete();
                $deletedByTable['password_reset_tokens'] = DB::table('password_reset_tokens')->delete();

                // 4. إعادة مزامنة تسلسلات الترقيم لتبدأ من 1 مجدداً
                $this->sequenceService->syncDefaultSequences();
            });

            // 5. تفريغ الكاش الذاكري وكاش الصلاحيات بعد نجاح الـ Commit
            Setting::clearRuntimeCache();
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $executedAt = Carbon::now()->toIso8601String();
            $totalDeleted = array_sum($deletedByTable);
            $totalReset = array_sum($resetByTable);

            Log::warning('تم تنفيذ عملية تصفير النظام بنجاح.', [
                'mode'           => $mode,
                'actor_id'       => $actor->id,
                'actor_username' => $actor->username,
                'ip_address'     => $ipAddress,
                'backup_file'    => $backupFile,
                'total_deleted'  => $totalDeleted,
                'total_reset'    => $totalReset,
                'deleted_counts' => $deletedByTable,
                'reset_counts'   => $resetByTable,
                'executed_at'    => $executedAt,
            ]);

            return [
                'mode'        => $mode,
                'backup_file' => $backupFile,
                'executed_at' => $executedAt,
                'summary'     => [
                    'total_deleted'    => $totalDeleted,
                    'total_reset'      => $totalReset,
                    'deleted_by_table' => $deletedByTable,
                    'reset_by_table'   => $resetByTable,
                ],
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * أخذ النسخة الاحتياطية الإجبارية قبل التصفير مع منع المتابعة في حال فشلها.
     *
     * @return array<string, mixed>
     */
    protected function createMandatoryBackup(string $mode, User $actor, ?string $ipAddress): array
    {
        try {
            $backup = $this->backupService->generateBackup();

            if (empty($backup['filename'])) {
                throw new RuntimeException('لم يُرجِع محرك النسخ الاحتياطي اسم ملف النسخة.');
            }

            return $backup;
        } catch (Throwable $e) {
            Log::critical('تم إيقاف عملية تصفير النظام بسبب فشل النسخة الاحتياطية الإجبارية.', [
                'mode'           => $mode,
                'actor_id'       => $actor->id,
                'actor_username' => $actor->username,
                'ip_address'     => $ipAddress,
                'error'          => $e->getMessage(),
            ]);

            throw new RuntimeException(
                'تم إيقاف التصفير لحماية بياناتك بسبب فشل إنشاء النسخة الاحتياطية الإجبارية: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * تفكيك الروابط الذاتية والدائرية في جداول الحركات والسنوات المالية قبل الحذف.
     */
    protected function nullifyTransactionalCircularReferences(string $mode): void
    {
        DB::table('sales')->whereNotNull('parent_id')->update(['parent_id' => null]);
        DB::table('purchases')->whereNotNull('parent_id')->update(['parent_id' => null]);
        DB::table('item_price_history_mains')->whereNotNull('rollback_main_id')->update(['rollback_main_id' => null]);

        if ($mode === self::MODE_TRANSACTIONS_ONLY) {
            DB::table('fiscal_years')->update([
                'status'                   => 'open',
                'closed_at'                => null,
                'closed_by'                => null,
                'closing_journal_entry_id' => null,
                'updated_at'               => now(),
            ]);
        } else {
            DB::table('fiscal_years')
                ->whereNotNull('closing_journal_entry_id')
                ->update(['closing_journal_entry_id' => null]);
        }
    }

    /**
     * حذف البيانات الأساسية وإعادة بناء الهياكل السيادية في وضع التصفير الكامل.
     *
     * @param  array<string, int>  $deletedByTable
     * @param  array<string, int>  $resetByTable
     */
    protected function executeFullMasterWipe(User $actor, array &$deletedByTable, array &$resetByTable): void
    {
        $keptUserIds = $this->resolveKeptUserIds($actor);

        // فك الارتباط الذاتي وروابط المستخدمين المتبقين قبل حذف الجداول الأساسية
        DB::table('users')->whereIn('id', $keptUserIds)->update([
            'store_id'                => null,
            'treasury_id'             => null,
            'bank_id'                 => null,
            'cost_center_id'          => null,
            'sales_representative_id' => null,
            'employee_id'             => null,
            'opening_balance'         => 0.0000,
            'current_balance'         => 0.0000,
            'updated_at'              => now(),
        ]);

        DB::table('categories')->whereNotNull('parent_id')->update(['parent_id' => null]);
        DB::table('cost_centers')->whereNotNull('parent_id')->update(['parent_id' => null]);
        DB::table('accounts')->where('is_system', false)->whereNotNull('parent_id')->update(['parent_id' => null]);

        foreach (array_keys(self::FULL_ONLY_TABLES) as $table) {
            $deletedByTable[$table] = DB::table($table)->delete();
        }

        // حذف المستخدمين الآخرين وتنظيف ارتباطات Spatie اليتيمة
        $userMorphClass = (new User())->getMorphClass();

        $deletedByTable['users'] = DB::table('users')
            ->whereNotIn('id', $keptUserIds)
            ->delete();

        $deletedByTable['model_has_roles'] = DB::table('model_has_roles')
            ->where('model_type', $userMorphClass)
            ->whereNotIn('model_id', $keptUserIds)
            ->delete();

        $deletedByTable['model_has_permissions'] = DB::table('model_has_permissions')
            ->where('model_type', $userMorphClass)
            ->whereNotIn('model_id', $keptUserIds)
            ->delete();

        // حذف الحسابات غير السيادية فقط وتصفير أرصدة الحسابات السيادية
        $deletedByTable['accounts'] = DB::table('accounts')
            ->where('is_system', false)
            ->delete();

        $resetByTable['accounts'] = DB::table('accounts')
            ->where('is_system', true)
            ->update([
                'opening_balance' => 0.00,
                'current_balance' => 0.00,
                'updated_at'      => now(),
            ]);

        // إعادة تهيئة البذور الهيكلية الآمنة دون المساس بالعملات المخصصة أو الإعدادات أو الترخيص
        app(FinancialStructureSeeder::class)->run();
        app(CurrencySeeder::class)->run();
        app(PriceListSeeder::class)->run();
    }

    /**
     * إلغاء جميع توكنات Sanctum ما عدا التوكن الحالي للمستخدم المنفّذ لتصله استجابة النجاح بأمان.
     */
    protected function revokeOtherUserTokens(User $actor): int
    {
        $currentToken = $actor->currentAccessToken();
        $currentTokenId = ($currentToken instanceof PersonalAccessToken) ? $currentToken->id : null;

        $query = DB::table('personal_access_tokens');
        if ($currentTokenId !== null) {
            $query->where('id', '!=', $currentTokenId);
        }

        return $query->delete();
    }

    /**
     * تحديد المستخدمين المحميين من الحذف في التصفير الكامل (system_core + المستخدم المنفّذ).
     *
     * @return array<int, int>
     */
    protected function resolveKeptUserIds(User $actor): array
    {
        $systemCoreId = $this->resolveSystemCoreUserId();

        return array_values(array_unique(array_filter([
            $systemCoreId,
            (int) $actor->id,
        ], static fn (?int $id): bool => $id !== null && $id > 0)));
    }

    /**
     * جلب معرف حساب النظام الآلي (system_core) إن وُجد دون افتراض قيمة ID ثابتة.
     */
    protected function resolveSystemCoreUserId(): ?int
    {
        $id = DB::table('users')
            ->where('username', 'system_core')
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * التحقق من صلاحية وضع التصفير الممرر.
     */
    protected function assertValidMode(string $mode): void
    {
        if (! array_key_exists($mode, self::CONFIRMATION_PHRASES)) {
            throw new InvalidArgumentException("وضع التصفير غير مدعوم: {$mode}");
        }
    }
}
