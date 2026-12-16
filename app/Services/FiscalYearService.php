<?php

namespace App\Services;

use App\Models\Account;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Purchase;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FiscalYearService
{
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
        $fiscalYear = FiscalYear::containingDate($dateString)->first();

        if (!$fiscalYear) {
            throw ValidationException::withMessages([
                'entry_date' => [
                    "التاريخ ({$dateString}) يقع خارج نطاق أي سنة مالية مسجلة في النظام."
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
        return DB::transaction(function () use ($data, $actorUserId) {
            $startDate = Carbon::parse($data['start_date'])->toDateString();
            $endDate = Carbon::parse($data['end_date'])->toDateString();

            $this->assertNoDateOverlap($startDate, $endDate);

            $status = $data['status'] ?? FiscalYear::STATUS_OPEN;
            $shouldClose = $status === FiscalYear::STATUS_CLOSED;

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

            if ($shouldClose) {
                return $this->closeFiscalYear($fiscalYear, $actorUserId);
            }

            return $fiscalYear->load(['closedByUser', 'closingJournalEntry'])->loadCount('journalEntries');
        });
    }

    /**
     * تحديث بيانات سنة مالية قائمة مع حماية التداخل ونطاق القيود المرتبطة
     */
    public function updateFiscalYear(FiscalYear $fiscalYear, array $data, ?int $actorUserId = null): FiscalYear
    {
        return DB::transaction(function () use ($fiscalYear, $data, $actorUserId) {
            /** @var FiscalYear $locked */
            $locked = FiscalYear::lockForUpdate()->findOrFail($fiscalYear->id);

            $startDate = Carbon::parse($data['start_date'])->toDateString();
            $endDate = Carbon::parse($data['end_date'])->toDateString();

            $this->assertNoDateOverlap($startDate, $endDate, $locked->id);
            $this->assertEntriesFitWithinRange($locked, $startDate, $endDate);

            $newStatus = $data['status'] ?? $locked->status;

            if ($newStatus === FiscalYear::STATUS_OPEN && $locked->isClosed()) {
                $locked = $this->reopenFiscalYear($locked);
            }

            $locked->update([
                'name'       => trim((string) $data['name']),
                'start_date' => $startDate,
                'end_date'   => $endDate,
                'notes'      => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
            ]);

            $this->attachUnassignedEntries($locked);

            if ($newStatus === FiscalYear::STATUS_CLOSED && $locked->isOpen()) {
                return $this->closeFiscalYear($locked, $actorUserId);
            }

            return $locked->refresh()->load(['closedByUser', 'closingJournalEntry'])->loadCount('journalEntries');
        });
    }

    /**
     * إغلاق سنة مالية مع توليد قيد إقفال آلي لتصفير الإيرادات والمصروفات وترحيل الصافي لحساب 2203
     */
    public function closeFiscalYear(FiscalYear $fiscalYear, ?int $actorUserId = null): FiscalYear
    {
        return DB::transaction(function () use ($fiscalYear, $actorUserId) {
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
     * التحقق من جاهزية السنة المالية للإغلاق (عدم وجود سنة سابقة مفتوحة أو حركات أرباح وخسائر غير مغطاة قبلها)
     *
     * @throws ValidationException
     */
    protected function assertReadyForClosing(FiscalYear $fiscalYear): void
    {
        $earlierOpen = FiscalYear::open()
            ->where('id', '!=', $fiscalYear->id)
            ->whereDate('start_date', '<', $fiscalYear->start_date->toDateString())
            ->orderBy('start_date')
            ->first();

        if ($earlierOpen) {
            throw ValidationException::withMessages([
                'fiscal_year' => [
                    "لا يمكن إغلاق السنة المالية ({$fiscalYear->name}) قبل إغلاق السنة المالية السابقة ({$earlierOpen->name})."
                ],
            ]);
        }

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

        if ($unassignedPriorPnl) {
            $earliestDate = Carbon::parse($unassignedPriorPnl->earliest_date)->toDateString();
            throw ValidationException::withMessages([
                'fiscal_year' => [
                    "توجد حركات إيرادات أو مصروفات سابقة غير مغطاة بسنة مالية منذ ({$earliestDate})؛ يرجى إنشاء سنة مالية للفترة السابقة وإغلاقها أولاً أو تعديل تاريخ البداية ليشملها."
                ],
            ]);
        }

        $pendingDraftPurchasesCount = Purchase::where('status', Purchase::STATUS_DRAFT)
            ->whereDate('invoice_date', '>=', $fiscalYear->start_date->toDateString())
            ->whereDate('invoice_date', '<=', $fiscalYear->end_date->toDateString())
            ->count();

        if ($pendingDraftPurchasesCount > 0) {
            throw ValidationException::withMessages([
                'fiscal_year' => [
                    "لا يمكن إقفال السنة المالية ({$fiscalYear->name}) لوجود ({$pendingDraftPurchasesCount}) فواتير مشتريات في وضع المسودة داخل نطاقها؛ يرجى اعتمادها أو حذفها أولاً."
                ],
            ]);
        }
    }

    /**
     * توليد قيد إقفال السنة المالية لتصفير حسابات الإيرادات (3*) والمصروفات (4*) وترحيل الصافي إلى 2203
     */
    protected function generateClosingEntry(FiscalYear $fiscalYear, ?int $actorUserId = null): ?JournalEntry
    {
        $pnlBalances = JournalEntryLine::query()
            ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts', 'journal_entry_lines.account_id', '=', 'accounts.id')
            ->whereNull('journal_entries.deleted_at')
            ->where('journal_entries.fiscal_year_id', $fiscalYear->id)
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

        $lines = [];
        $totalClosingDebit = 0.00;
        $totalClosingCredit = 0.00;

        foreach ($pnlBalances as $row) {
            $netDebit = round((float) $row->total_debit - (float) $row->total_credit, 2);
            if ($netDebit == 0.0) {
                continue;
            }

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
                $totalClosingCredit += $netDebit;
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
                $totalClosingDebit += $amount;
            }
        }

        if (empty($lines)) {
            return null;
        }

        $netResult = round($totalClosingDebit - $totalClosingCredit, 2);
        if ($netResult != 0.0) {
            $retainedAccount = $this->ensureRetainedEarningsAccount();

            if ($netResult > 0) {
                // صافي ربح: يُرحّل دائناً إلى حساب الأرباح والخسائر المرحلة (2203)
                $lines[] = [
                    'account_id' => $retainedAccount->id,
                    'debit'      => 0.00,
                    'credit'     => $netResult,
                    'line_notes' => "ترحيل صافي أرباح السنة المالية ({$fiscalYear->name}) إلى الأرباح المرحلة",
                ];
            } else {
                // صافي خسارة: يُرحّل مديناً إلى حساب الأرباح والخسائر المرحلة (2203)
                $lines[] = [
                    'account_id' => $retainedAccount->id,
                    'debit'      => abs($netResult),
                    'credit'     => 0.00,
                    'line_notes' => "ترحيل صافي خسائر السنة المالية ({$fiscalYear->name}) إلى الأرباح والخسائر المرحلة",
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
