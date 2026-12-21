<?php

namespace App\Services;

use App\Models\JournalEntry;
use App\Models\Account;
use App\Models\CostCenter;
use App\Models\Sequence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use Exception;

class JournalEntryService
{
    protected FiscalYearService $fiscalYearService;
    protected SequenceService $sequenceService;

    public function __construct(
        ?FiscalYearService $fiscalYearService = null,
        ?SequenceService $sequenceService = null
    ) {
        $this->fiscalYearService = $fiscalYearService ?? app(FiscalYearService::class);
        $this->sequenceService = $sequenceService ?? app(SequenceService::class);
    }

    /**
     * إنشاء قيد أو سند مالي جديد مع تحديث الأرصدة الحالية والافتتاحية بأمان
     */
    public function createEntry(array $data): JournalEntry
    {
        return DB::transaction(function () use ($data) {
            $fiscalYear = $this->fiscalYearService->resolveForEntryDate($data['entry_date']);

            $entryNumber = !empty($data['entry_number'])
                ? (string) $data['entry_number']
                : $this->sequenceService->generateNumber(
                    Sequence::MODEL_JOURNAL_ENTRY,
                    null,
                    $data['entry_date']
                );

            // 1. إنشاء رأس القيد/السند
            $journalEntry = JournalEntry::create([
                'entry_number'   => $entryNumber,
                'entry_date'     => $data['entry_date'],
                'type'           => $data['type'],
                'notes'          => $data['notes'] ?? null,
                'user_id'        => Auth::id() ?? ($data['user_id'] ?? null),
                'fiscal_year_id' => $fiscalYear?->id,
            ]);

            $accountChanges = [];
            $subLedgerChanges = [];

            // جلب جميع الحسابات في الذاكرة لمرة واحدة لتسريع عملية تتبع شجرة الآباء
            $allAccounts = Account::all()->keyBy('id');

            // التحقق الدفاعي من إلزامية وصلاحية مراكز التكلفة قبل تسجيل الأسطر
            $this->validateLinesCostCenters($data['lines'], $allAccounts, (string) $data['type']);

            // 2. تسجيل الأسطر وتجميع الأثر المالي للحسابات العامة والمساندة
            foreach ($data['lines'] as $line) {
                $journalEntry->lines()->create([
                    'account_id'      => $line['account_id'],
                    'cost_center_id'  => $line['cost_center_id'] ?? null,
                    'debit'           => $line['debit'],
                    'credit'          => $line['credit'],
                    'line_notes'      => $line['line_notes'] ?? null,
                    'sub_ledger_type' => $line['sub_ledger_type'] ?? null,
                    'sub_ledger_id'   => $line['sub_ledger_id'] ?? null,
                ]);

                // حساب الأثر المالي للحساب العام وتصعيده في الشجرة
                $this->calculateNetEffect(
                    $line['account_id'],
                    $line['debit'],
                    $line['credit'],
                    $accountChanges,
                    $allAccounts
                );

                // حساب الأثر المالي للحساب المساعد (إن وجد)
                if (!empty($line['sub_ledger_type']) && !empty($line['sub_ledger_id'])) {
                    $this->calculateSubLedgerEffect(
                        $line['sub_ledger_type'],
                        $line['sub_ledger_id'],
                        $line['debit'],
                        $line['credit'],
                        $subLedgerChanges
                    );
                }
            }

            // 3. تطبيق وتحديث الأرصدة في قاعدة البيانات
            $this->applyAccountChanges($accountChanges);
            $this->applySubLedgerChanges($subLedgerChanges, $data['type']);

            return $journalEntry;
        });
    }

    /**
     * تعديل قيد مالي مع معالجة أثر الأسطر القديمة والجديدة على الأرصدة.
     *
     * يسمح الخيار $allowHistoricalUpdate لمسار تعديل فاتورة البيع بتحديث قيد
     * قديم التاريخ. يبقى المنع مفعلاً افتراضياً لبقية أنواع تعديل القيود.
     */
    public function updateEntry(
        JournalEntry $journalEntry,
        array $data,
        bool $allowHistoricalUpdate = false,
        bool $allowClosingMutation = false
    ): JournalEntry {
        if ($journalEntry->type === JournalEntry::TYPE_CLOSING && !$allowClosingMutation) {
            throw ValidationException::withMessages([
                'type' => ['لا يمكن تعديل قيد الإقفال السنوي مباشرة؛ يرجى إعادة فتح السنة المالية أولاً.'],
            ]);
        }

        // قيد ترحيل الرواتب لا يُعدَّل أبداً؛ التصحيح يكون بإلغاء الترحيل وإعادة ترحيل الشهر
        if ($journalEntry->payrollRun()->exists()) {
            throw ValidationException::withMessages([
                'type' => ['هذا القيد ناتج عن ترحيل رواتب ولا يمكن تعديله مباشرة؛ ألغِ الترحيل من شاشة ترحيل الرواتب ثم أعد ترحيل الشهر.'],
            ]);
        }

        $this->fiscalYearService->assertEntryDateAllowed($journalEntry->entry_date);
        $fiscalYear = $this->fiscalYearService->resolveForEntryDate($data['entry_date']);

        if (
            !$allowHistoricalUpdate
            && $journalEntry->type !== 'opening_balance'
            && !Carbon::parse($journalEntry->entry_date)->isSameDay(Carbon::now())
        ) {
            throw new Exception('لا يمكن تعديل القيود أو السندات المالية العائدة لأيام سابقة مباشرة. يرجى إلغاؤها بقيد عكسي.');
        }

        return DB::transaction(function () use ($journalEntry, $data, $fiscalYear) {
            $accountChanges = [];
            $subLedgerChanges = [];
            $allAccounts = Account::all()->keyBy('id');

            // 1. مسح الأثر المالي القديم كاملاً عبر عكس القيم
            foreach ($journalEntry->lines as $oldLine) {
                $this->calculateNetEffect(
                    $oldLine->account_id,
                    -$oldLine->debit,
                    -$oldLine->credit,
                    $accountChanges,
                    $allAccounts
                );

                if (!empty($oldLine->sub_ledger_type) && !empty($oldLine->sub_ledger_id)) {
                    $this->calculateSubLedgerEffect(
                        $oldLine->sub_ledger_type,
                        $oldLine->sub_ledger_id,
                        -$oldLine->debit,
                        -$oldLine->credit,
                        $subLedgerChanges
                    );
                }
            }

            // التراجع عن الأثر المالي القديم في الجداول المساعدة حسب نوع القيد الأصلي
            $this->applySubLedgerChanges($subLedgerChanges, $journalEntry->type);

            // تصفير التغييرات المساعدة لاستقبال أثر الأسطر الجديدة
            $subLedgerChanges = [];

            // 2. حذف أسطر القيد القديمة فيزيائياً من قاعدة البيانات
            $journalEntry->lines()->forceDelete();

            // 3. تحديث بيانات رأس القيد/السند مع الإبقاء على السجل ورقمه
            $journalEntry->update([
                'entry_number'   => !empty($data['entry_number']) ? $data['entry_number'] : $journalEntry->entry_number,
                'entry_date'     => $data['entry_date'],
                'type'           => $data['type'],
                'notes'          => $data['notes'] ?? null,
                'fiscal_year_id' => $fiscalYear?->id,
            ]);

            // التحقق الدفاعي من إلزامية وصلاحية مراكز التكلفة للأسطر الجديدة قبل تعديل القيد
            $this->validateLinesCostCenters($data['lines'], $allAccounts, (string) $data['type']);

            // 4. تطبيق الأثر المالي الجديد وتخزين الأسطر المعدلة
            foreach ($data['lines'] as $newLine) {
                $journalEntry->lines()->create([
                    'account_id'      => $newLine['account_id'],
                    'cost_center_id'  => $newLine['cost_center_id'] ?? null,
                    'debit'           => $newLine['debit'],
                    'credit'          => $newLine['credit'],
                    'line_notes'      => $newLine['line_notes'] ?? null,
                    'sub_ledger_type' => $newLine['sub_ledger_type'] ?? null,
                    'sub_ledger_id'   => $newLine['sub_ledger_id'] ?? null,
                ]);

                $this->calculateNetEffect(
                    $newLine['account_id'],
                    $newLine['debit'],
                    $newLine['credit'],
                    $accountChanges,
                    $allAccounts
                );

                if (!empty($newLine['sub_ledger_type']) && !empty($newLine['sub_ledger_id'])) {
                    $this->calculateSubLedgerEffect(
                        $newLine['sub_ledger_type'],
                        $newLine['sub_ledger_id'],
                        $newLine['debit'],
                        $newLine['credit'],
                        $subLedgerChanges
                    );
                }
            }

            // 5. تطبيق صافي تحديثات الحسابات والأثر الجديد للدفاتر المساعدة
            $this->applyAccountChanges($accountChanges);
            $this->applySubLedgerChanges($subLedgerChanges, $data['type']);

            return $journalEntry->refresh();
        });
    }

    /**
     * حذف قيد مالي (حذف ناعم) مع عكس الأثر من الأرصدة الافتتاحية والحالية تتابعياً
     */
    public function deleteEntry(
        JournalEntry $journalEntry,
        bool $allowClosingMutation = false,
        bool $allowPayrollMutation = false
    ): bool {
        if ($journalEntry->type === JournalEntry::TYPE_CLOSING && !$allowClosingMutation) {
            throw ValidationException::withMessages([
                'type' => ['لا يمكن حذف قيد الإقفال السنوي مباشرة؛ يرجى إعادة فتح السنة المالية أولاً.'],
            ]);
        }

        // قيد ترحيل الرواتب يُحذف فقط عبر إلغاء الترحيل من PayrollService حتى لا ينفصل الترحيل عن قيده
        if (!$allowPayrollMutation && $journalEntry->payrollRun()->exists()) {
            throw ValidationException::withMessages([
                'type' => ['هذا القيد ناتج عن ترحيل رواتب ولا يمكن حذفه مباشرة؛ ألغِ الترحيل من شاشة ترحيل الرواتب.'],
            ]);
        }

        $this->fiscalYearService->assertEntryDateAllowed($journalEntry->entry_date);

        return DB::transaction(function () use ($journalEntry) {
            $accountChanges = [];
            $subLedgerChanges = [];
            $allAccounts = Account::all()->keyBy('id');

            // 1. التراجع وعكس الأثر المالي لجميع الأسطر قبل الحذف
            foreach ($journalEntry->lines as $line) {
                $this->calculateNetEffect(
                    $line->account_id,
                    -$line->debit,
                    -$line->credit,
                    $accountChanges,
                    $allAccounts
                );

                if (!empty($line->sub_ledger_type) && !empty($line->sub_ledger_id)) {
                    $this->calculateSubLedgerEffect(
                        $line->sub_ledger_type,
                        $line->sub_ledger_id,
                        -$line->debit,
                        -$line->credit,
                        $subLedgerChanges
                    );
                }
            }

            // 2. تطبيق التحديثات العكسية للأرصدة
            $this->applyAccountChanges($accountChanges);
            $this->applySubLedgerChanges($subLedgerChanges, $journalEntry->type);

            // 3. تحرير الفهرس الفريد لرقم القيد لضمان إمكانية إعادة استخدام الرقم
            $journalEntry->update([
                'entry_number' => $journalEntry->entry_number . '_deleted_' . Carbon::now()->timestamp
            ]);

            // 4. تنفيذ الحذف الناعم التتابعي للأسطر ورأس المستند
            $journalEntry->lines()->delete();
            return $journalEntry->delete();
        });
    }

    /**
     * التحقق الدفاعي من إلزامية مركز التكلفة للحسابات المفعّل عليها ومن صلاحية المركز المختار
     *
     * @throws ValidationException
     */
    private function validateLinesCostCenters(
        array $lines,
        \Illuminate\Support\Collection $allAccounts,
        string $entryType = JournalEntry::TYPE_JOURNAL
    ): void {
        if ($entryType === JournalEntry::TYPE_CLOSING) {
            return;
        }

        $costCenterIds = array_values(array_unique(array_filter(array_column($lines, 'cost_center_id'))));

        $costCentersMap = !empty($costCenterIds)
            ? CostCenter::whereIn('id', $costCenterIds)->get()->keyBy('id')
            : collect();

        $parentCostCenterIds = !empty($costCenterIds)
            ? CostCenter::whereIn('parent_id', $costCenterIds)->pluck('parent_id')->unique()->all()
            : [];

        $errors = [];

        foreach ($lines as $index => $line) {
            $accountId = $line['account_id'] ?? null;
            $costCenterId = !empty($line['cost_center_id']) ? (int) $line['cost_center_id'] : null;
            $account = $accountId ? $allAccounts->get($accountId) : null;

            if ($account && $account->requires_cost_center && !$costCenterId) {
                $errors["lines.{$index}.cost_center_id"][] = "الحساب ({$account->name}) يتطلب تحديد مركز تكلفة.";
            }

            if ($costCenterId) {
                $costCenter = $costCentersMap->get($costCenterId);
                if (!$costCenter) {
                    $errors["lines.{$index}.cost_center_id"][] = 'مركز التكلفة المحدد غير موجود.';
                } elseif (!$costCenter->is_active) {
                    $errors["lines.{$index}.cost_center_id"][] = 'مركز التكلفة المحدد غير مفعل حالياً.';
                } elseif (in_array($costCenterId, $parentCostCenterIds, true)) {
                    $errors["lines.{$index}.cost_center_id"][] = 'لا يمكن الربط المباشر بمركز تكلفة رئيسي له فروع. يرجى اختيار مركز فرعي نهائي.';
                }
            }
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * حساب الأثر المالي وتصعيده شجرياً مع تغطية الحسابات العكسية
     */
    private function calculateNetEffect(
        int $accountId,
        float $debit,
        float $credit,
        array &$changes,
        \Illuminate\Support\Collection $allAccounts
    ): void {
        $currentId = $accountId;

        while ($currentId) {
            $account = $allAccounts->get($currentId);
            if (!$account) {
                break;
            }

            if ($account->nature === 'debit') {
                $nodeEffect = $debit - $credit;
            } else {
                $nodeEffect = $credit - $debit;
            }

            if (!isset($changes[$currentId])) {
                $changes[$currentId] = 0;
            }
            $changes[$currentId] += $nodeEffect;

            $currentId = $account->parent_id;
        }
    }

    /**
     * حساب وتجميع الأثر المالي المباشر في الذاكرة للدفاتر المساعدة
     */
    private function calculateSubLedgerEffect(
        string $type,
        int $id,
        float $debit,
        float $credit,
        array &$subChanges
    ): void {
        if (
            str_contains(strtolower($type), 'supplier')
            || $type === \App\Models\SalesRepresentative::class
            || $type === \App\Models\Employee::class
        ) {
            $netEffect = $credit - $debit;
        } else {
            $netEffect = $debit - $credit;
        }

        $compositeKey = "{$type}:{$id}";

        if (!isset($subChanges[$compositeKey])) {
            $subChanges[$compositeKey] = [
                'type'   => $type,
                'id'     => $id,
                'effect' => 0.00,
            ];
        }

        $subChanges[$compositeKey]['effect'] += $netEffect;
    }

    /**
     * تحديث أرصدة شجرة الحسابات العامة دفعة واحدة بطريقة تمنع التعارض
     */
    private function applyAccountChanges(array $changes): void
    {
        ksort($changes);

        foreach ($changes as $accountId => $netEffect) {
            if (round($netEffect, 4) == 0) {
                continue;
            }

            $account = Account::lockForUpdate()->find($accountId);

            if ($account) {
                $account->current_balance += $netEffect;
                $account->save();
            }
        }
    }

    /**
     * تحديث أرصدة الجداول المساعدة بالاعتماد على اسم الكلاس الكامل الموثوق
     */
    private function applySubLedgerChanges(array $subChanges, string $entryType): void
    {
        ksort($subChanges);

        foreach ($subChanges as $change) {
            if (round($change['effect'], 4) == 0) {
                continue;
            }

            // الكلاس يأتي صريحاً ومطابقاً للقيمة المخزنة في قاعدة البيانات
            $modelClass = $change['type'];

            if (class_exists($modelClass)) {
                $subLedgerInstance = $modelClass::lockForUpdate()->find($change['id']);

                if ($subLedgerInstance) {
                    $subLedgerInstance->current_balance += $change['effect'];

                    if ($entryType === 'opening_balance') {
                        $subLedgerInstance->opening_balance += $change['effect'];
                    }

                    $subLedgerInstance->save();
                }
            }
        }
    }
}
