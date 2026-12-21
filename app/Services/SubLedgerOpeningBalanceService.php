<?php

namespace App\Services;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Services\JournalEntryService;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;

class SubLedgerOpeningBalanceService
{
    protected JournalEntryService $journalEntryService;
    protected FiscalYearService $fiscalYearService;

    public function __construct(
        JournalEntryService $journalEntryService,
        ?FiscalYearService $fiscalYearService = null
    ) {
        $this->journalEntryService = $journalEntryService;
        $this->fiscalYearService = $fiscalYearService ?? app(FiscalYearService::class);
    }

    /**
     * المزامنة الذكية للرصيد الافتتاحي المضمن للحساب المساعد مع حسابات رأس المال الحقيقية مباشرة
     */
    public function syncOpeningBalance(Model $subLedger, float $amount): void
    {
        $subLedgerBaseName = class_basename($subLedger);
        $entryNumber = "OP-" . strtoupper($subLedgerBaseName) . "-{$subLedger->id}";

        // البحث عن القيد الافتتاحي القديم المرتبط بالكيان المساعد إن وجد
        $oldEntry = JournalEntry::where('entry_number', $entryNumber)->first();

        $roundedNew = round($amount, 2);
        $roundedCurrentOpening = round((float) ($subLedger->opening_balance ?? 0), 2);
        $entryExists = $oldEntry !== null;

        // إذا لم تتغير قيمة الرصيد الافتتاحي وكان القيد متزامناً بالفعل، نتجنب لمسه لحماية السنوات المغلقة
        if (
            $roundedNew == $roundedCurrentOpening
            && (($roundedNew == 0.0 && !$entryExists) || ($roundedNew != 0.0 && $entryExists))
        ) {
            return;
        }

        // 1. حالة التصفير: عند تعديل الرصيد الافتتاحي إلى صفر، يتم حذف القيد وعكس أثره فوراً
        if ($roundedNew == 0) {
            if ($oldEntry) {
                $this->journalEntryService->deleteEntry($oldEntry);
            }
            return;
        }

        // 2. التوجيه الذكي المباشر لحساب رأس المال المتوافق مع طبيعة الكيان المساعد بدون حساب وسيط
        $contraCode = Account::CODE_PAID_CAPITAL; // الافتراضي للحسابات النقدية والتجارية (2201)

        // إذا كان الكيان المساعد مستقبلاً مخزناً أو صنفاً، يوجه لحساب رأس مال الأصول والمخزون (2202)
        if (in_array(strtolower($subLedgerBaseName), ['item', 'store', 'stockadjustment'])) {
            $contraCode = Account::CODE_ASSET_CAPITAL;
        }

        // جلب حساب رأس المال المستهدف مباشرة من قاعدة البيانات (مبذّر مسبقاً ويستحيل حذفه)
        $contraAccount = Account::where('code', $contraCode)->firstOrFail();

        // 3. بناء هيكل خطوط القيد المزدوج المتوازن تلقائياً
        $lines = [];
        $isCreditNature = str_contains(strtolower(get_class($subLedger)), 'supplier')
            || $subLedger instanceof \App\Models\SalesRepresentative
            || $subLedger instanceof \App\Models\Employee;
        $absAmount = abs(round($amount, 2));
        $subLedgerGetsDebit = $isCreditNature ? ($amount < 0) : ($amount > 0);

        if ($subLedgerGetsDebit) {
            // الكيانات المدينة الموجبة (أو الدائنة السالبة كمديونية مندوب): الحساب المساعد مدين، وحساب رأس المال دائن
            $lines[] = [
                'account_id'      => $subLedger->account_id,
                'debit'           => $absAmount,
                'credit'          => 0.00,
                'line_notes'      => "رصيد افتتاحى تلقائى مضمن للكيان: {$subLedger->name}",
                'sub_ledger_type' => get_class($subLedger),
                'sub_ledger_id'   => $subLedger->id,
            ];

            $lines[] = [
                'account_id'      => $contraAccount->id,
                'debit'           => 0.00,
                'credit'          => $absAmount,
                'line_notes'      => "الطرف الدائن المقابل المقفل فى حساب: {$contraAccount->name}",
                'sub_ledger_type' => null,
                'sub_ledger_id'   => null,
            ];
        } else {
            // الكيانات الدائنة الموجبة (الموردين والمناديب): الحساب المساعد دائن، وحساب رأس المال مدين
            $lines[] = [
                'account_id'      => $subLedger->account_id,
                'debit'           => 0.00,
                'credit'          => $absAmount,
                'line_notes'      => "رصيد افتتاحى تلقائى مضمن للكيان: {$subLedger->name}",
                'sub_ledger_type' => get_class($subLedger),
                'sub_ledger_id'   => $subLedger->id,
            ];

            $lines[] = [
                'account_id'      => $contraAccount->id,
                'debit'           => $absAmount,
                'credit'          => 0.00,
                'line_notes'      => "الطرف المدين المقابل المقفل فى حساب: {$contraAccount->name}",
                'sub_ledger_type' => null,
                'sub_ledger_id'   => null,
            ];
        }

        // تجهيز مصفوفة البيانات الكاملة (Payload) المتوافقة مع سيرفيس القيود
        $payload = [
            'entry_number' => $entryNumber,
            'entry_date'   => $this->fiscalYearService->resolveDefaultOpeningEntryDate(),
            'type'         => 'opening_balance',
            'notes'        => "قيد صامت ومولد تلقائياً للأرصدة الافتتاحية المضمنة مقفل فى حساب: {$contraAccount->name}",
            'lines'        => $lines,
        ];

        // 4. تنفيذ العملية بأمان: التعديل وإعادة الحساب إذا كان موجوداً، أو الإنشاء لأول مرة
        if ($oldEntry) {
            $this->journalEntryService->updateEntry($oldEntry, $payload);
        } else {
            $this->journalEntryService->createEntry($payload);
        }
    }
}
