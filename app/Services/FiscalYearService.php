<?php

namespace App\Services;

use App\Models\Account;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\OpeningStock;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Models\Voucher;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class FiscalYearService
{
    protected OnlineBackupService $backupService;

    public function __construct(?OnlineBackupService $backupService = null)
    {
        $this->backupService = $backupService ?? app(OnlineBackupService::class);
    }

    /**
     * التحقق من وجود أي سنة مالية مسجلة في النظام (للتشغيل الآمن في بيئة الإنتاج)
     */
    public function hasAnyFiscalYears(): bool
    {
        return FiscalYear::exists();
    }

    /**
     * تحديد السنة المالية المطابقة لتاريخ القيد والتحقق من أن الفترة مفتوحة.
     * يعيد null عند عدم وجود أي سنوات مالية في النظام لضمان عدم تعطل العملاء الحاليين.
     *
     * @throws ValidationException
     */
    public function resolveForEntryDate(string|Carbon $entryDate): ?FiscalYear
    {
        if (!$this->hasAnyFiscalYears()) {
            return null;
        }

        $dateString = Carbon::parse($entryDate)->toDateString();
        $fiscalYear = FiscalYear::containingDate($dateString)
            ->sharedLock()
            ->first();

        if (!$fiscalYear) {
            throw ValidationException::withMessages([
                'entry_date' => [
                    "التاريخ ({$dateString}) يقع خارج نطاق أي سنة مالية مسجلة في النظام؛ يرجى إنشاء أو فتح السنة المالية المناسبة لهذه الفترة أولاً."
                ],
            ]);
        }

        if ($fiscalYear->isClosed()) {
            throw ValidationException::withMessages([
                'entry_date' => [
                    "لا يمكن إنشاء أو تعديل أو حذف قيود مالية في السنة المالية المغلقة ({$fiscalYear->name})."
                ],
            ]);
        }

        return $fiscalYear;
    }

    /**
     * التحقق من صلاحية تاريخ قيد مالي قائم للتعديل أو الحذف ضمن الفترات المفتوحة
     *
     * @throws ValidationException
     */
    public function assertEntryDateAllowed(string|Carbon $entryDate): ?FiscalYear
    {
        return $this->resolveForEntryDate($entryDate);
    }

    /**
     * تحديد تاريخ القيد الافتتاحي الملائم للدفاتر المساعدة مع مراعاة السنوات المالية المفتوحة
     */
    public function resolveDefaultOpeningEntryDate(): string
    {
        $startOfYear = Carbon::now()->startOfYear()->toDateString();

        if (!$this->hasAnyFiscalYears()) {
            return $startOfYear;
        }

        if (FiscalYear::open()->containingDate($startOfYear)->exists()) {
            return $startOfYear;
        }

        $today = Carbon::today()->toDateString();
        $todayOpenYear = FiscalYear::open()->containingDate($today)->first();
        if ($todayOpenYear) {
            return $todayOpenYear->start_date->toDateString();
        }

        $latestOpenYear = FiscalYear::open()->orderByDesc('start_date')->first();
        if ($latestOpenYear) {
            return $latestOpenYear->start_date->toDateString();
        }

        return $startOfYear;
    }

    /**
     * إنشاء سنة مالية جديدة مع منع تداخل التواريخ وربط القيود السابقة غير المرتبطة تلقائياً
     */
    public function createFiscalYear(array $data, ?int $actorUserId = null): FiscalYear
    {
        $status = $data['status'] ?? FiscalYear::STATUS_OPEN;
        $shouldClose = $status === FiscalYear::STATUS_CLOSED;

        $fiscalYear = DB::transaction(function () use ($data) {
            $startDate = Carbon::parse($data['start_date'])->toDateString();
            $endDate = Carbon::parse($data['end_date'])->toDateString();

            $this->assertNoDateOverlap($startDate, $endDate);

            $fiscalYear = FiscalYear::create([
                'name'       => trim((string) $data['name']),
                'start_date' => $startDate,
                'end_date'   => $endDate,
                'status'     => FiscalYear::STATUS_OPEN,
                'notes'      => $data['notes'] ?? null,
                'closed_at'  => null,
                'closed_by'  => null,
            ]);

            $this->attachUnassignedEntries($fiscalYear);

            return $fiscalYear;
        });

        if ($shouldClose) {
            return $this->closeFiscalYear($fiscalYear, $actorUserId);
        }

        return $fiscalYear->load(['closedByUser', 'closingJournalEntry'])->loadCount('journalEntries');
    }

    /**
     * تحديث بيانات سنة مالية قائمة مع حماية التداخل ونطاق القيود المرتبطة
     */
    public function updateFiscalYear(FiscalYear $fiscalYear, array $data, ?int $actorUserId = null): FiscalYear
    {
        $shouldClose = false;

        $updated = DB::transaction(function () use ($fiscalYear, $data, &$shouldClose) {
            /** @var FiscalYear $locked */
            $locked = FiscalYear::lockForUpdate()->findOrFail($fiscalYear->id);

            $startDate = Carbon::parse($data['start_date'])->toDateString();
            $endDate = Carbon::parse($data['end_date'])->toDateString();

            $this->assertNoDateOverlap($startDate, $endDate, $locked->id);
            $this->assertEntriesFitWithinRange($locked, $startDate, $endDate);

            $newStatus = $data['status'] ?? $locked->status;

            $datesChanged = $startDate !== $locked->start_date->toDateString()
                || $endDate !== $locked->end_date->toDateString();

            if ($locked->isClosed() && $newStatus === FiscalYear::STATUS_CLOSED && $datesChanged) {
                throw ValidationException::withMessages([
                    'start_date' => [
                        "لا يمكن تعديل نطاق تواريخ السنة المالية المغلقة ({$locked->name})؛ يرجى إعادة فتحها أولاً ليُعاد احتساب قيد الإقفال بشكل سليم."
                    ],
                ]);
            }

            if ($newStatus === FiscalYear::STATUS_OPEN && $locked->isClosed()) {
                $locked = $this->reopenFiscalYear($locked);
            }

            $locked->update([
                'name'       => trim((string) $data['name']),
                'start_date' => $startDate,
                'end_date'   => $endDate,
                'notes'      => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
            ]);

            if ($locked->isOpen()) {
                $this->attachUnassignedEntries($locked);
            }

            $shouldClose = $newStatus === FiscalYear::STATUS_CLOSED && $locked->isOpen();

            return $locked->refresh();
        });

        if ($shouldClose) {
            return $this->closeFiscalYear($updated, $actorUserId);
        }

        return $updated->load(['closedByUser', 'closingJournalEntry'])->loadCount('journalEntries');
    }

    /**
     * إغلاق سنة مالية مع أخذ نسخة احتياطية مميزة ومحمية قبل الترحيل وتوليد قيد إقفال لتصفير الإيرادات والمصروفات لحساب 2203
     */
    public function closeFiscalYear(FiscalYear $fiscalYear, ?int $actorUserId = null): FiscalYear
    {
        /** @var FiscalYear $current */
        $current = FiscalYear::findOrFail($fiscalYear->id);

        if ($current->isClosed()) {
            throw ValidationException::withMessages([
                'status' => ['هذه السنة المالية مغلقة بالفعل.'],
            ]);
        }

        // فحص الجاهزية قبل أخذ النسخة الاحتياطية لتجنب توليد ملفات باكب مهدرة عند وجود موانع
        $this->assertReadyForClosing($current);

        // أخذ نسخة احتياطية مميزة ومحمية خارج الـ Transaction؛ يتوقف الإغلاق فوراً عند فشلها
        $backupFile = $this->createPreCloseBackup($current, $actorUserId);

        $closed = DB::transaction(function () use ($fiscalYear, $actorUserId) {
            /** @var FiscalYear $locked */
            $locked = FiscalYear::lockForUpdate()->findOrFail($fiscalYear->id);

            if ($locked->isClosed()) {
                throw ValidationException::withMessages([
                    'status' => ['هذه السنة المالية مغلقة بالفعل.'],
                ]);
            }

            $this->attachUnassignedEntries($locked);
            $this->assertReadyForClosing($locked);

            $closingEntry = $this->generateClosingEntry($locked, $actorUserId);

            $locked->update([
                'status'                   => FiscalYear::STATUS_CLOSED,
                'closed_at'                => Carbon::now(),
                'closed_by'                => $actorUserId,
                'closing_journal_entry_id' => $closingEntry?->id,
            ]);

            return $locked->refresh()->load(['closedByUser', 'closingJournalEntry'])->loadCount('journalEntries');
        });

        $closed->setAttribute('pre_close_backup_file', $backupFile);

        return $closed;
    }

    /**
     * أخذ النسخة الاحتياطية المميزة والمحمية قبل إقفال السنة المالية مع إيقاف الإقفال عند فشلها
     */
    protected function createPreCloseBackup(FiscalYear $fiscalYear, ?int $actorUserId = null): string
    {
        try {
            $backup = $this->backupService->generateFiscalYearBackup($fiscalYear);
            $fileName = (string) ($backup['filename'] ?? '');

            if ($fileName === '') {
                throw new RuntimeException('لم يُرجِع محرك النسخ الاحتياطي اسم ملف النسخة.');
            }

            Log::info('تم إنشاء نسخة احتياطية مميزة قبل إقفال السنة المالية.', [
                'fiscal_year_id'   => $fiscalYear->id,
                'fiscal_year_name' => $fiscalYear->name,
                'actor_user_id'    => $actorUserId,
                'backup_file'      => $fileName,
            ]);

            return $fileName;
        } catch (Throwable $e) {
            Log::critical('تم إيقاف إقفال السنة المالية بسبب فشل النسخة الاحتياطية المميزة.', [
                'fiscal_year_id'   => $fiscalYear->id,
                'fiscal_year_name' => $fiscalYear->name,
                'actor_user_id'    => $actorUserId,
                'error'            => $e->getMessage(),
            ]);

            throw new RuntimeException(
                'تم إيقاف إقفال السنة المالية لحماية بياناتك بسبب فشل إنشاء النسخة الاحتياطية المميزة: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * إعادة فتح سنة مالية مغلقة مع عكس وحذف قيد الإقفال السنوي آلياً
     */
    public function reopenFiscalYear(FiscalYear $fiscalYear): FiscalYear
    {
        return DB::transaction(function () use ($fiscalYear) {
            /** @var FiscalYear $locked */
            $locked = FiscalYear::lockForUpdate()->findOrFail($fiscalYear->id);

            if ($locked->isOpen()) {
                throw ValidationException::withMessages([
                    'status' => ['هذه السنة المالية مفتوحة بالفعل.'],
                ]);
            }

            $laterClosed = FiscalYear::where('status', FiscalYear::STATUS_CLOSED)
                ->where('id', '!=', $locked->id)
                ->whereDate('start_date', '>', $locked->start_date->toDateString())
                ->orderBy('start_date')
                ->first();

            if ($laterClosed) {
                throw ValidationException::withMessages([
                    'fiscal_year' => [
                        "لا يمكن إعادة فتح السنة المالية ({$locked->name}) لوجود سنة مالية لاحقة مغلقة ({$laterClosed->name})."
                    ],
                ]);
            }

            $closingEntryId = $locked->closing_journal_entry_id;

            // فتح السنة أولاً حتى يسمح محرك القيود بعكس وحذف قيد الإقفال داخل نطاقها
            $locked->update([
                'status'                   => FiscalYear::STATUS_OPEN,
                'closed_at'                => null,
                'closed_by'                => null,
                'closing_journal_entry_id' => null,
            ]);

            if ($closingEntryId) {
                $closingEntry = JournalEntry::find($closingEntryId);
                if ($closingEntry) {
                    $journalService = new JournalEntryService($this);
                    $journalService->deleteEntry($closingEntry, true);
                }
            }

            return $locked->refresh()->load(['closedByUser', 'closingJournalEntry'])->loadCount('journalEntries');
        });
    }

    /**
     * حذف سنة مالية ناعماً فقط إذا كانت مفتوحة وغير مرتبطة بقيود محاسبية
     */
    public function deleteFiscalYear(FiscalYear $fiscalYear): void
    {
        DB::transaction(function () use ($fiscalYear) {
            /** @var FiscalYear $locked */
            $locked = FiscalYear::lockForUpdate()->findOrFail($fiscalYear->id);

            if ($locked->isClosed()) {
                throw ValidationException::withMessages([
                    'fiscal_year' => ['لا يمكن حذف سنة مالية مغلقة؛ يرجى إعادة فتحها أولاً إذا لم تكن مرتبطة بقيود.'],
                ]);
            }

            if ($locked->journalEntries()->exists()) {
                throw ValidationException::withMessages([
                    'fiscal_year' => ['لا يمكن حذف هذه السنة المالية لارتباطها بقيود محاسبية مسجلة في النظام.'],
                ]);
            }

            // تحرير الاسم الفريد قبل الحذف الناعم للسماح بإعادة استخدامه مستقبلاً
            $locked->update([
                'name' => $locked->name . '_deleted_' . Carbon::now()->timestamp,
            ]);

            $locked->delete();
        });
    }

    /**
     * التحقق من عدم تداخل نطاق التواريخ مع أي سنة مالية أخرى قائمة
     */
    protected function assertNoDateOverlap(string $startDate, string $endDate, ?int $ignoreId = null): void
    {
        $overlapping = FiscalYear::when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate)
            ->first();

        if ($overlapping) {
            throw ValidationException::withMessages([
                'start_date' => [
                    "نطاق السنة المالية يتداخل مع السنة المالية ({$overlapping->name}: من {$overlapping->start_date->format('Y-m-d')} إلى {$overlapping->end_date->format('Y-m-d')})."
                ],
            ]);
        }
    }

    /**
     * منع تقليص تواريخ السنة المالية بما يخرج قيودها المرتبطة عن النطاق الجديد
     */
    protected function assertEntriesFitWithinRange(FiscalYear $fiscalYear, string $startDate, string $endDate): void
    {
        $hasOutOfRangeEntries = $fiscalYear->journalEntries()
            ->where(function ($q) use ($startDate, $endDate) {
                $q->whereDate('entry_date', '<', $startDate)
                    ->orWhereDate('entry_date', '>', $endDate);
            })
            ->exists();

        if ($hasOutOfRangeEntries) {
            throw ValidationException::withMessages([
                'start_date' => [
                    'لا يمكن تعديل نطاق التواريخ لأن هناك قيوداً محاسبية مرتبطة بهذه السنة تقع خارج النطاق الجديد.'
                ],
            ]);
        }
    }

    /**
     * معاينة جاهزية إغلاق السنة المالية والأرباح/الخسائر المتوقعة والمسودات المعلقة دون أي تعديل على البيانات
     *
     * @return array<string, mixed>
     */
    public function getClosingPreview(FiscalYear $fiscalYear): array
    {
        $start = $fiscalYear->start_date->toDateString();
        $end = $fiscalYear->end_date->toDateString();
        $blockers = [];
        $warnings = [];

        if ($fiscalYear->isClosed()) {
            $blockers[] = 'هذه السنة المالية مغلقة بالفعل.';
        }

        $earlierOpen = $this->findEarlierOpenFiscalYear($fiscalYear);
        if ($earlierOpen) {
            $blockers[] = "لا يمكن إغلاق السنة المالية ({$fiscalYear->name}) قبل إغلاق السنة المالية السابقة ({$earlierOpen->name}).";
        }

        $earliestUnassignedPnlDate = $this->findEarliestUnassignedPriorPnlDate($fiscalYear);
        if ($earliestUnassignedPnlDate !== null) {
            $blockers[] = "توجد حركات إيرادات أو مصروفات سابقة غير مغطاة بسنة مالية منذ ({$earliestUnassignedPnlDate})؛ يرجى إنشاء سنة مالية للفترة السابقة وإغلاقها أولاً أو تعديل تاريخ البداية ليشملها.";
        }

        $pendingDrafts = $this->collectPendingDraftCounts($fiscalYear);
        $totalPendingDrafts = array_sum($pendingDrafts);
        if ($totalPendingDrafts > 0) {
            $details = $this->formatPendingDraftsSummary($pendingDrafts);
            $blockers[] = "لا يمكن إقفال السنة المالية ({$fiscalYear->name}) لوجود مستندات في وضع المسودة داخل نطاقها: ({$details})؛ يرجى اعتمادها أو حذفها أو تعديل تاريخها أولاً.";
        }

        $entriesCount = JournalEntry::query()
            ->where(function ($q) use ($fiscalYear, $start, $end) {
                $q->where('fiscal_year_id', $fiscalYear->id)
                    ->orWhere(function ($unassigned) use ($start, $end) {
                        $unassigned->whereNull('fiscal_year_id')
                            ->whereDate('entry_date', '>=', $start)
                            ->whereDate('entry_date', '<=', $end);
                    });
            })
            ->count();

        $pnlBalances = $this->queryFiscalYearPnlBalances($fiscalYear, true);
        $totalRevenues = 0.00;
        $totalExpenses = 0.00;
        $totalClosingDebit = 0.00;
        $totalClosingCredit = 0.00;
        $hasClosingLines = false;

        foreach ($pnlBalances as $row) {
            $netDebit = round((float) $row->total_debit - (float) $row->total_credit, 2);
            if ($netDebit == 0.0) {
                continue;
            }

            $hasClosingLines = true;
            if ($netDebit > 0) {
                $totalClosingCredit += $netDebit;
            } else {
                $totalClosingDebit += abs($netDebit);
            }

            if (str_starts_with((string) $row->account_code, '3')) {
                $totalRevenues += ((float) $row->total_credit - (float) $row->total_debit);
            } else {
                $totalExpenses += ((float) $row->total_debit - (float) $row->total_credit);
            }
        }

        $netResult = round($totalClosingDebit - $totalClosingCredit, 2);
        $outcomeType = $netResult > 0 ? 'profit' : ($netResult < 0 ? 'loss' : 'break_even');
        $outcomeLabel = match ($outcomeType) {
            'profit' => 'صافي ربح',
            'loss'   => 'صافي خسارة',
            default  => 'تعادل (بدون ربح أو خسارة)',
        };

        if (!$hasClosingLines) {
            $warnings[] = 'لا توجد أرصدة إيرادات أو مصروفات لإقفالها في هذه السنة؛ سيتم إغلاق الفترة بدون توليد قيد إقفال.';
        }

        $nextDay = $fiscalYear->end_date->copy()->addDay()->toDateString();
        $nextFiscalYear = FiscalYear::open()->containingDate($nextDay)->first();
        if (!$nextFiscalYear) {
            $warnings[] = "لا توجد سنة مالية مفتوحة تغطي اليوم التالي ({$nextDay})؛ يُرجى إنشاء السنة المالية التالية قبل ذلك التاريخ لتفادي توقف تسجيل الفواتير والسندات.";
        }

        $unassignedOpeningQuery = JournalEntry::query()
            ->whereNull('fiscal_year_id')
            ->where('type', JournalEntry::TYPE_OPENING_BALANCE);
        $unassignedOpeningCount = (clone $unassignedOpeningQuery)->count();
        $earliestUnassignedOpening = $unassignedOpeningCount > 0
            ? (clone $unassignedOpeningQuery)->min('entry_date')
            : null;
        $earliestUnassignedOpeningDate = $earliestUnassignedOpening
            ? Carbon::parse($earliestUnassignedOpening)->toDateString()
            : null;

        if ($unassignedOpeningCount > 0) {
            $warnings[] = "توجد ({$unassignedOpeningCount}) قيود أرصدة افتتاحية غير مرتبطة بأي سنة مالية (أقدمها بتاريخ {$earliestUnassignedOpeningDate})؛ قد يتعذر تعديل الأرصدة الافتتاحية لتلك الكيانات لاحقاً.";
        }

        $retainedAccount = Account::withTrashed()
            ->where('code', Account::CODE_RETAINED_EARNINGS)
            ->first();

        return [
            'fiscal_year' => [
                'id'         => $fiscalYear->id,
                'name'       => $fiscalYear->name,
                'start_date' => $start,
                'end_date'   => $end,
                'status'     => $fiscalYear->status,
            ],
            'can_close'                      => $fiscalYear->isOpen() && empty($blockers),
            'entries_count'                  => $entriesCount,
            'pending_drafts'                 => array_merge($pendingDrafts, ['total' => $totalPendingDrafts]),
            'earlier_open_fiscal_year'       => $earlierOpen ? [
                'id'         => $earlierOpen->id,
                'name'       => $earlierOpen->name,
                'start_date' => $earlierOpen->start_date->toDateString(),
                'end_date'   => $earlierOpen->end_date->toDateString(),
            ] : null,
            'earliest_unassigned_pnl_date'   => $earliestUnassignedPnlDate,
            'has_next_year'                  => $nextFiscalYear !== null,
            'next_day_date'                  => $nextDay,
            'next_fiscal_year'               => $nextFiscalYear ? [
                'id'         => $nextFiscalYear->id,
                'name'       => $nextFiscalYear->name,
                'start_date' => $nextFiscalYear->start_date->toDateString(),
                'end_date'   => $nextFiscalYear->end_date->toDateString(),
            ] : null,
            'unassigned_opening_entries_count'       => $unassignedOpeningCount,
            'earliest_unassigned_opening_entry_date' => $earliestUnassignedOpeningDate,
            'closing_summary'                => [
                'total_revenues'                 => round($totalRevenues, 2),
                'total_expenses'                 => round($totalExpenses, 2),
                'net_result'                     => $netResult,
                'outcome_type'                   => $outcomeType,
                'outcome_label'                  => $outcomeLabel,
                'will_generate_closing_entry'    => $hasClosingLines,
                'retained_earnings_account_code' => Account::CODE_RETAINED_EARNINGS,
                'retained_earnings_account_name' => $retainedAccount?->name ?? 'حساب الأرباح والخسائر المرحلة / المبقاة المتراكمة',
            ],
            'blockers' => $blockers,
            'warnings' => $warnings,
        ];
    }

    /**
     * التحقق من جاهزية السنة المالية للإغلاق (عدم وجود سنة سابقة مفتوحة أو حركات أرباح وخسائر غير مغطاة أو مسودات معلقة)
     *
     * @throws ValidationException
     */
    protected function assertReadyForClosing(FiscalYear $fiscalYear): void
    {
        $earlierOpen = $this->findEarlierOpenFiscalYear($fiscalYear);

        if ($earlierOpen) {
            throw ValidationException::withMessages([
                'fiscal_year' => [
                    "لا يمكن إغلاق السنة المالية ({$fiscalYear->name}) قبل إغلاق السنة المالية السابقة ({$earlierOpen->name})."
                ],
            ]);
        }

        $earliestDate = $this->findEarliestUnassignedPriorPnlDate($fiscalYear);

        if ($earliestDate !== null) {
            throw ValidationException::withMessages([
                'fiscal_year' => [
                    "توجد حركات إيرادات أو مصروفات سابقة غير مغطاة بسنة مالية منذ ({$earliestDate})؛ يرجى إنشاء سنة مالية للفترة السابقة وإغلاقها أولاً أو تعديل تاريخ البداية ليشملها."
                ],
            ]);
        }

        $pendingDrafts = $this->collectPendingDraftCounts($fiscalYear);
        if (array_sum($pendingDrafts) > 0) {
            $details = $this->formatPendingDraftsSummary($pendingDrafts);
            throw ValidationException::withMessages([
                'fiscal_year' => [
                    "لا يمكن إقفال السنة المالية ({$fiscalYear->name}) لوجود مستندات في وضع المسودة داخل نطاقها: ({$details})؛ يرجى اعتمادها أو حذفها أو تعديل تاريخها أولاً."
                ],
            ]);
        }
    }

    /**
     * جلب أقدم سنة مالية سابقة لا تزال مفتوحة إن وجدت
     */
    protected function findEarlierOpenFiscalYear(FiscalYear $fiscalYear): ?FiscalYear
    {
        return FiscalYear::open()
            ->where('id', '!=', $fiscalYear->id)
            ->whereDate('start_date', '<', $fiscalYear->start_date->toDateString())
            ->orderBy('start_date')
            ->first();
    }

    /**
     * جلب أقدم تاريخ لحركة إيرادات أو مصروفات غير مرتبطة بسنة مالية قبل بداية السنة المستهدفة
     */
    protected function findEarliestUnassignedPriorPnlDate(FiscalYear $fiscalYear): ?string
    {
        $unassignedPriorPnl = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts', 'journal_entry_lines.account_id', '=', 'accounts.id')
            ->whereNull('journal_entries.deleted_at')
            ->whereNull('journal_entries.fiscal_year_id')
            ->where('journal_entries.type', '!=', JournalEntry::TYPE_CLOSING)
            ->whereDate('journal_entries.entry_date', '<', $fiscalYear->start_date->toDateString())
            ->where(function ($q) {
                $q->where('accounts.code', 'like', '3%')
                  ->orWhere('accounts.code', 'like', '4%');
            })
            ->groupBy('journal_entry_lines.account_id')
            ->havingRaw('ABS(COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0)) > 0.009')
            ->selectRaw('MIN(journal_entries.entry_date) as earliest_date')
            ->orderBy('earliest_date')
            ->first();

        return $unassignedPriorPnl
            ? Carbon::parse($unassignedPriorPnl->earliest_date)->toDateString()
            : null;
    }

    /**
     * حصر جميع المستندات في وضع المسودة داخل نطاق السنة المالية
     *
     * @return array<string, int>
     */
    protected function collectPendingDraftCounts(FiscalYear $fiscalYear): array
    {
        $start = $fiscalYear->start_date->toDateString();
        $end = $fiscalYear->end_date->toDateString();

        return [
            'purchases'         => Purchase::where('status', Purchase::STATUS_DRAFT)
                ->whereDate('invoice_date', '>=', $start)
                ->whereDate('invoice_date', '<=', $end)
                ->count(),
            'sales'             => Sale::where('status', Sale::STATUS_DRAFT)
                ->whereDate('invoice_date', '>=', $start)
                ->whereDate('invoice_date', '<=', $end)
                ->count(),
            'vouchers'          => Voucher::where('status', Voucher::STATUS_DRAFT)
                ->whereDate('voucher_date', '>=', $start)
                ->whereDate('voucher_date', '<=', $end)
                ->count(),
            'opening_stocks'    => OpeningStock::where('status', OpeningStock::STATUS_DRAFT)
                ->whereDate('opening_date', '>=', $start)
                ->whereDate('opening_date', '<=', $end)
                ->count(),
            'stock_adjustments' => StockAdjustment::where('status', StockAdjustment::STATUS_DRAFT)
                ->whereDate('adjustment_date', '>=', $start)
                ->whereDate('adjustment_date', '<=', $end)
                ->count(),
            'stock_transfers'   => StockTransfer::where('status', StockTransfer::STATUS_DRAFT)
                ->whereDate('transfer_date', '>=', $start)
                ->whereDate('transfer_date', '<=', $end)
                ->count(),
        ];
    }

    /**
     * صياغة ملخص عربي واضح للمسودات المعلقة حسب النوع
     *
     * @param  array<string, int>  $counts
     */
    protected function formatPendingDraftsSummary(array $counts): string
    {
        $labels = [
            'purchases'         => 'فواتير مشتريات',
            'sales'             => 'فواتير مبيعات',
            'vouchers'          => 'سندات مالية',
            'opening_stocks'    => 'مستندات بضاعة أول مدة',
            'stock_adjustments' => 'تسويات جردية',
            'stock_transfers'   => 'تحويلات مخزنية',
        ];

        $parts = [];
        foreach ($labels as $key => $label) {
            $count = (int) ($counts[$key] ?? 0);
            if ($count > 0) {
                $parts[] = "{$count} {$label}";
            }
        }

        return implode('، ', $parts);
    }

    /**
     * استعلام أرصدة الإيرادات (3*) والمصروفات (4*) للسنة المالية المحددة
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    protected function queryFiscalYearPnlBalances(FiscalYear $fiscalYear, bool $includeUnassignedInRange = false)
    {
        $start = $fiscalYear->start_date->toDateString();
        $end = $fiscalYear->end_date->toDateString();

        return JournalEntryLine::query()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts', 'journal_entry_lines.account_id', '=', 'accounts.id')
            ->whereNull('journal_entries.deleted_at')
            ->where(function ($q) use ($fiscalYear, $includeUnassignedInRange, $start, $end) {
                $q->where('journal_entries.fiscal_year_id', $fiscalYear->id);
                if ($includeUnassignedInRange) {
                    $q->orWhere(function ($unassigned) use ($start, $end) {
                        $unassigned->whereNull('journal_entries.fiscal_year_id')
                            ->whereDate('journal_entries.entry_date', '>=', $start)
                            ->whereDate('journal_entries.entry_date', '<=', $end);
                    });
                }
            })
            ->where('journal_entries.type', '!=', JournalEntry::TYPE_CLOSING)
            ->where(function ($q) {
                $q->where('accounts.code', 'like', '3%')
                  ->orWhere('accounts.code', 'like', '4%');
            })
            ->groupBy(
                'journal_entry_lines.account_id',
                'journal_entry_lines.cost_center_id',
                'journal_entry_lines.sub_ledger_type',
                'journal_entry_lines.sub_ledger_id',
                'accounts.code',
                'accounts.name'
            )
            ->selectRaw('journal_entry_lines.account_id, journal_entry_lines.cost_center_id, journal_entry_lines.sub_ledger_type, journal_entry_lines.sub_ledger_id, accounts.code as account_code, accounts.name as account_name, COALESCE(SUM(journal_entry_lines.debit), 0) as total_debit, COALESCE(SUM(journal_entry_lines.credit), 0) as total_credit')
            ->orderBy('accounts.code')
            ->get();
    }

    /**
     * توليد قيد إقفال السنة المالية لتصفير حسابات الإيرادات (3*) والمصروفات (4*) وترحيل صافي كل مركز تكلفة إلى 2203
     */
    protected function generateClosingEntry(FiscalYear $fiscalYear, ?int $actorUserId = null): ?JournalEntry
    {
        $pnlBalances = $this->queryFiscalYearPnlBalances($fiscalYear);

        $lines = [];
        $netByCostCenter = [];

        foreach ($pnlBalances as $row) {
            $netDebit = round((float) $row->total_debit - (float) $row->total_credit, 2);
            if ($netDebit == 0.0) {
                continue;
            }

            // صافي النتيجة لكل مركز تكلفة (الموجب ربح والسالب خسارة، والمفتاح 0 للأسطر بلا مركز)
            $costCenterKey = (int) $row->cost_center_id;
            $netByCostCenter[$costCenterKey] = ($netByCostCenter[$costCenterKey] ?? 0.00) - $netDebit;

            $subLedgerType = !empty($row->sub_ledger_type) ? (string) $row->sub_ledger_type : null;
            $subLedgerId = !empty($row->sub_ledger_id) ? (int) $row->sub_ledger_id : null;

            if ($netDebit > 0) {
                $lines[] = [
                    'account_id'      => (int) $row->account_id,
                    'cost_center_id'  => $row->cost_center_id ? (int) $row->cost_center_id : null,
                    'sub_ledger_type' => $subLedgerType,
                    'sub_ledger_id'   => $subLedgerId,
                    'debit'           => 0.00,
                    'credit'          => $netDebit,
                    'line_notes'      => "إقفال حساب ({$row->account_name}) للسنة المالية {$fiscalYear->name}",
                ];
            } else {
                $amount = abs($netDebit);
                $lines[] = [
                    'account_id'      => (int) $row->account_id,
                    'cost_center_id'  => $row->cost_center_id ? (int) $row->cost_center_id : null,
                    'sub_ledger_type' => $subLedgerType,
                    'sub_ledger_id'   => $subLedgerId,
                    'debit'           => $amount,
                    'credit'          => 0.00,
                    'line_notes'      => "إقفال حساب ({$row->account_name}) للسنة المالية {$fiscalYear->name}",
                ];
            }
        }

        if (empty($lines)) {
            return null;
        }

        $netByCostCenter = array_filter(
            array_map(fn (float $net) => round($net, 2), $netByCostCenter),
            fn (float $net) => $net != 0.0
        );

        if (!empty($netByCostCenter)) {
            $retainedAccount = $this->ensureRetainedEarningsAccount();

            // سطر مستقل لكل مركز حتى تحمل أرباح كل فرع المرحلة مركزه بدلاً من سطر إجمالي بلا مركز
            foreach ($netByCostCenter as $costCenterKey => $netResult) {
                $isProfit = $netResult > 0;

                // الربح يُرحّل دائناً والخسارة مدينة إلى حساب الأرباح والخسائر المرحلة (2203)
                $lines[] = [
                    'account_id'     => $retainedAccount->id,
                    'cost_center_id' => $costCenterKey ?: null,
                    'debit'          => $isProfit ? 0.00 : abs($netResult),
                    'credit'         => $isProfit ? $netResult : 0.00,
                    'line_notes'     => $isProfit
                        ? "ترحيل صافي أرباح السنة المالية ({$fiscalYear->name}) إلى الأرباح المرحلة"
                        : "ترحيل صافي خسائر السنة المالية ({$fiscalYear->name}) إلى الأرباح والخسائر المرحلة",
                ];
            }
        }

        $baseEntryNumber = "CLOSE-FY-{$fiscalYear->id}";
        $entryNumber = JournalEntry::withTrashed()->where('entry_number', $baseEntryNumber)->exists()
            ? "{$baseEntryNumber}-" . Carbon::now()->format('YmdHis')
            : $baseEntryNumber;

        $journalService = new JournalEntryService($this);

        return $journalService->createEntry([
            'entry_number' => $entryNumber,
            'entry_date'   => $fiscalYear->end_date->toDateString(),
            'type'         => JournalEntry::TYPE_CLOSING,
            'notes'        => "قيد إقفال السنة المالية ({$fiscalYear->name}) وترحيل صافي النتيجة إلى الأرباح والخسائر المرحلة",
            'user_id'      => $actorUserId,
            'lines'        => $lines,
        ]);
    }

    /**
     * التحقق من وجود حساب الأرباح والخسائر المرحلة (2203) واستعادته أو إنشاؤه للعملاء القدامى
     */
    protected function ensureRetainedEarningsAccount(): Account
    {
        $account = Account::withTrashed()->where('code', Account::CODE_RETAINED_EARNINGS)->first();
        if ($account) {
            if ($account->trashed()) {
                $account->restore();
            }
            return $account;
        }

        $equityParent = Account::withTrashed()->where('code', '22')->first()
            ?? Account::withTrashed()->where('code', '2')->first();

        if ($equityParent && $equityParent->trashed()) {
            $equityParent->restore();
        }

        return Account::create([
            'parent_id'       => $equityParent?->id,
            'name'            => 'حساب الأرباح والخسائر المرحلة / المبقاة المتراكمة',
            'code'            => Account::CODE_RETAINED_EARNINGS,
            'type'            => 'system',
            'nature'          => 'credit',
            'opening_balance' => 0.00,
            'current_balance' => 0.00,
        ]);
    }

    /**
     * ربط القيود التاريخية غير المرتبطة بسنة مالية التي يقع تاريخها ضمن نطاق السنة
     */
    protected function attachUnassignedEntries(FiscalYear $fiscalYear): int
    {
        return JournalEntry::whereNull('fiscal_year_id')
            ->whereDate('entry_date', '>=', $fiscalYear->start_date->toDateString())
            ->whereDate('entry_date', '<=', $fiscalYear->end_date->toDateString())
            ->update(['fiscal_year_id' => $fiscalYear->id]);
    }
}
