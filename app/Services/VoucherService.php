<?php

namespace App\Services;

use App\Models\Voucher;
use App\Models\JournalEntry;
use App\Models\Account;
use App\Models\Customer;
use App\Models\SalesRepresentative;
use App\Models\Treasury;
use App\Models\Bank;
use App\Models\Setting;
use App\Services\JournalEntryService;
use App\Services\InstallmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use Exception;

class VoucherService
{
    protected JournalEntryService $journalService;
    protected InstallmentService $installmentService;

    public function __construct(
        JournalEntryService $journalService,
        InstallmentService $installmentService
    ) {
        $this->journalService = $journalService;
        $this->installmentService = $installmentService;
    }

    /**
     * جلب السندات المالية المقسمة صفحات مع تطبيق فلاتر التصفية والبحث بشكل ديناميكي ميكانيكي
     */
    public function getPaginatedVouchers(array $filters = [], int $perPage = 15)
    {
        $relations = ['account', 'costCenter', 'salesRepresentative', 'fundAccount', 'treasury', 'bank', 'subLedger', 'user', 'confirmer', 'journalEntry', 'targetSale:id,invoice_number'];

        if (Setting::get('sales_enable_installments', false)) {
            $relations[] = 'installmentPayments.installment';
            $relations[] = 'installmentPayments.sale';
        }

        return Voucher::with($relations)
            ->when($filters['source'] ?? null, function ($query, $source) {
                return $query->where('source', $source);
            })
            ->when(array_key_exists('allowed_voucher_types', $filters), function ($query) use ($filters) {
                $allowed = $filters['allowed_voucher_types'];
                return empty($allowed)
                    ? $query->whereRaw('1 = 0')
                    : $query->whereIn('voucher_type', $allowed);
            })
            ->when($filters['voucher_type'] ?? null, function ($query, $voucherType) {
                return $query->where('voucher_type', $voucherType);
            })
            ->when($filters['status'] ?? null, function ($query, $status) {
                return $query->where('status', $status);
            })
            ->when($filters['payment_method'] ?? null, function ($query, $paymentMethod) {
                return $query->where('payment_method', $paymentMethod);
            })
            ->when($filters['cost_center_id'] ?? null, function ($query, $costCenterId) {
                return $query->where('cost_center_id', $costCenterId);
            })
            ->when($filters['scoped_treasury_id'] ?? null, function ($query, $treasuryId) {
                return $query->where(function ($q) use ($treasuryId) {
                    $q->where('payment_method', '!=', 'cash')
                      ->orWhere('treasury_id', (int) $treasuryId);
                });
            })
            ->when($filters['scoped_bank_id'] ?? null, function ($query, $bankId) {
                return $query->where(function ($q) use ($bankId) {
                    $q->where('payment_method', '!=', 'bank')
                      ->orWhere('bank_id', (int) $bankId);
                });
            })
            ->when($filters['sales_representative_id'] ?? null, function ($query, $salesRepId) {
                return $query->where('sales_representative_id', $salesRepId);
            })
            ->when($filters['search'] ?? null, function ($query, $search) {
                return $query->where(function ($q) use ($search) {
                    $q->where('voucher_number', 'like', "%{$search}%")
                      ->orWhere('notes', 'like', "%{$search}%");
                });
            })
            ->latest('voucher_date')
            ->paginate($perPage);
    }

    /**
     * معالجة وحفظ سند مالي جديد (مسودة بدون أثر مالي أو مؤكد مع توليد قيده المحاسبي فوراً)
     */
    public function createVoucher(array $data, int $userId): Voucher
    {
        return DB::transaction(function () use ($data, $userId) {
            $skipAutoSettle = !empty($data['skip_auto_installment_settlement']);
            $autoSettleInstallments = ($data['voucher_type'] ?? null) === 'receipt'
                && filter_var($data['auto_settle_installments'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $status = $data['status'] ?? Voucher::STATUS_CONFIRMED;
            $isDraft = $status === Voucher::STATUS_DRAFT;

            unset($data['skip_auto_installment_settlement']);

            $voucherData = array_merge($data, [
                'status'                   => $status,
                'auto_settle_installments' => $autoSettleInstallments,
                'user_id'                  => $userId,
                'confirmed_by'             => $isDraft ? null : $userId,
                'confirmed_at'             => $isDraft ? null : now(),
            ]);
            $voucherData = array_merge($voucherData, $this->resolveSalesRepresentativeCommission($voucherData));

            // إنشاء السند المالي وتخزين قنوات الحسابات المساعدة
            $voucher = Voucher::create($voucherData);

            // المسودة لا تولّد قيداً محاسبياً ولا تسوّي أقساطاً حتى يتم اعتمادها صراحةً
            if (!$isDraft) {
                $journalEntry = $this->generateJournalEntry($voucher);
                $voucher->update(['journal_entry_id' => $journalEntry->id]);

                if (!$skipAutoSettle && $autoSettleInstallments && $voucher->voucher_type === 'receipt') {
                    $this->installmentService->autoSettleFromReceiptVoucher($voucher);
                }
            }

            return $voucher->load($this->defaultRelations());
        });
    }

    /**
     * تعديل وتحديث سند مالي قائم (مسودة / ترقية مسودة إلى مؤكد / مؤكد مع إعادة موازنة القيد)
     */
    public function updateVoucher(Voucher $voucher, array $data, ?int $userId = null): Voucher
    {
        return DB::transaction(function () use ($voucher, $data, $userId) {
            /** @var Voucher $lockedVoucher */
            $lockedVoucher = Voucher::whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            $wasDraft = $lockedVoucher->isDraft();

            $targetStatus = $data['status'] ?? $lockedVoucher->status ?? Voucher::STATUS_CONFIRMED;
            if (!$wasDraft && $targetStatus === Voucher::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'status' => 'لا يمكن إرجاع السند المؤكد والمرحّل إلى مسودة.',
                ]);
            }

            $targetType = $data['voucher_type'] ?? $lockedVoucher->voucher_type;
            $autoSettleInstallments = array_key_exists('auto_settle_installments', $data)
                ? ($targetType === 'receipt' && filter_var($data['auto_settle_installments'], FILTER_VALIDATE_BOOLEAN))
                : null;

            unset($data['skip_auto_installment_settlement']);

            $isNowDraft = $targetStatus === Voucher::STATUS_DRAFT;

            // المسودة: تحديث البيانات فقط بدون إنشاء قيد أو تسوية أقساط
            if ($wasDraft && $isNowDraft) {
                $updateData = array_merge($data, [
                    'status'       => Voucher::STATUS_DRAFT,
                    'confirmed_by' => null,
                    'confirmed_at' => null,
                ]);
                if ($autoSettleInstallments !== null) {
                    $updateData['auto_settle_installments'] = $autoSettleInstallments;
                } elseif ($targetType !== 'receipt') {
                    $updateData['auto_settle_installments'] = false;
                }
                $updateData = array_merge($updateData, $this->resolveSalesRepresentativeCommission($updateData, $lockedVoucher));
                $lockedVoucher->update($updateData);

                return $lockedVoucher->load($this->defaultRelations());
            }

            // ترقية مسودة إلى مؤكد مع التعديل في خطوة واحدة
            if ($wasDraft && !$isNowDraft) {
                $effectiveAutoSettle = $autoSettleInstallments !== null
                    ? $autoSettleInstallments
                    : ($targetType === 'receipt' && (bool) $lockedVoucher->auto_settle_installments);

                $updateData = array_merge($data, [
                    'status'                   => Voucher::STATUS_CONFIRMED,
                    'auto_settle_installments' => $effectiveAutoSettle,
                    'confirmed_by'             => $userId ?? $lockedVoucher->user_id,
                    'confirmed_at'             => now(),
                ]);
                $updateData = array_merge($updateData, $this->resolveSalesRepresentativeCommission($updateData, $lockedVoucher));
                $lockedVoucher->update($updateData);

                $newEntry = $this->generateJournalEntry($lockedVoucher);
                $lockedVoucher->update(['journal_entry_id' => $newEntry->id]);

                if ($lockedVoucher->voucher_type === 'receipt' && $effectiveAutoSettle) {
                    $this->installmentService->autoSettleFromReceiptVoucher($lockedVoucher);
                }

                return $lockedVoucher->load($this->defaultRelations());
            }

            // السند المؤكد: عكس الأقساط والقيد القديم ثم إعادة البناء
            $hadInstallmentPayments = $lockedVoucher->installmentPayments()->exists();
            if ($hadInstallmentPayments) {
                $this->installmentService->reverseVoucherPayments($lockedVoucher);
            }

            if ($lockedVoucher->journal_entry_id) {
                $oldEntry = JournalEntry::find($lockedVoucher->journal_entry_id);
                if ($oldEntry) {
                    $this->journalService->deleteEntry($oldEntry);

                    // تنظيف السطر نهائياً لتفريغ الفهرس الفريد ومنع كراش التعديل المتزامن
                    $oldEntry->forceDelete();
                }
            }

            $shouldAutoSettle = $lockedVoucher->voucher_type === 'receipt'
                && ($autoSettleInstallments === true || ($autoSettleInstallments === null && $hadInstallmentPayments));

            $updateData = array_merge($data, [
                'status'                   => Voucher::STATUS_CONFIRMED,
                'auto_settle_installments' => $shouldAutoSettle,
            ]);
            $updateData = array_merge($updateData, $this->resolveSalesRepresentativeCommission($updateData, $lockedVoucher));
            $lockedVoucher->update($updateData);

            $newEntry = $this->generateJournalEntry($lockedVoucher);
            $lockedVoucher->update(['journal_entry_id' => $newEntry->id]);

            if ($lockedVoucher->voucher_type === 'receipt' && $shouldAutoSettle) {
                $this->installmentService->autoSettleFromReceiptVoucher($lockedVoucher);
            }

            return $lockedVoucher->load($this->defaultRelations());
        });
    }

    /**
     * اعتماد وترحيل مسودة سند مالي إلى سند مؤكد مع توليد قيده اليومي وتسوية الأقساط إن طُلبت
     */
    public function confirmVoucher(Voucher $voucher, int $userId): Voucher
    {
        return DB::transaction(function () use ($voucher, $userId) {
            /** @var Voucher $lockedVoucher */
            $lockedVoucher = Voucher::whereKey($voucher->id)->lockForUpdate()->firstOrFail();

            if (!$lockedVoucher->isDraft()) {
                throw ValidationException::withMessages([
                    'status' => 'هذا السند معتمد ومرحّل مسبقاً.',
                ]);
            }

            $commissionData = $this->resolveSalesRepresentativeCommission([], $lockedVoucher);
            $lockedVoucher->update(array_merge($commissionData, [
                'status'       => Voucher::STATUS_CONFIRMED,
                'confirmed_by' => $userId,
                'confirmed_at' => now(),
            ]));

            $journalEntry = $this->generateJournalEntry($lockedVoucher);
            $lockedVoucher->update(['journal_entry_id' => $journalEntry->id]);

            if ($lockedVoucher->voucher_type === 'receipt' && $lockedVoucher->auto_settle_installments) {
                $this->installmentService->autoSettleFromReceiptVoucher($lockedVoucher);
            }

            return $lockedVoucher->load($this->defaultRelations());
        });
    }

    /**
     * حذف السند مالياً وعكس أثره وقيوده (أو حذف المسودة مباشرة بدون عكس قيود)
     */
    public function deleteVoucher(Voucher $voucher): void
    {
        DB::transaction(function () use ($voucher) {
            /** @var Voucher $lockedVoucher */
            $lockedVoucher = Voucher::whereKey($voucher->id)->lockForUpdate()->firstOrFail();

            if (!$lockedVoucher->isDraft()) {
                // عكس تسوية الأقساط المرتبطة بسند القبض قبل حذفه
                $this->installmentService->reverseVoucherPayments($lockedVoucher);

                if ($lockedVoucher->journal_entry_id) {
                    $oldEntry = JournalEntry::find($lockedVoucher->journal_entry_id);
                    if ($oldEntry) {
                        $this->journalService->deleteEntry($oldEntry);
                    }
                }
            }

            // الحذف الأرشيفي الآمن للمستند (Soft Delete)
            $lockedVoucher->delete();
        });
    }

    /**
     * العلاقات القياسية المحملة مع السند المالي
     *
     * @return array<int, string>
     */
    private function defaultRelations(): array
    {
        $relations = ['account', 'costCenter', 'salesRepresentative', 'fundAccount', 'treasury', 'bank', 'subLedger', 'user', 'confirmer', 'journalEntry', 'targetSale:id,invoice_number'];
        if (Setting::get('sales_enable_installments', false)) {
            $relations[] = 'installmentPayments.installment';
            $relations[] = 'installmentPayments.sale';
        }

        return $relations;
    }

    /**
     * استنتاج مندوب المبيعات واحتساب لقطة عمولة التحصيل لسندات قبض العملاء فقط (عند تفعيل النظام)
     *
     * @return array{sales_representative_id: int|null, commission_rate: float|null, commission_amount: float}
     */
    protected function resolveSalesRepresentativeCommission(array $voucherData, ?Voucher $existingVoucher = null): array
    {
        if (!Setting::get('sales_enable_representatives', false)) {
            if ($existingVoucher !== null) {
                return [
                    'sales_representative_id' => $existingVoucher->sales_representative_id,
                    'commission_rate'         => $existingVoucher->commission_rate,
                    'commission_amount'       => (float) ($existingVoucher->commission_amount ?? 0.00),
                ];
            }

            return [
                'sales_representative_id' => null,
                'commission_rate'         => null,
                'commission_amount'       => 0.00,
            ];
        }

        $voucherType = $voucherData['voucher_type'] ?? ($existingVoucher?->voucher_type ?? null);
        $subLedgerType = $voucherData['sub_ledger_type'] ?? ($existingVoucher?->sub_ledger_type ?? null);
        $subLedgerId = $voucherData['sub_ledger_id'] ?? ($existingVoucher?->sub_ledger_id ?? null);

        if ($voucherType !== 'receipt' || $subLedgerType !== Customer::class) {
            return [
                'sales_representative_id' => null,
                'commission_rate'         => null,
                'commission_amount'       => 0.00,
            ];
        }

        if (array_key_exists('sales_representative_id', $voucherData)) {
            $repId = !empty($voucherData['sales_representative_id']) ? (int) $voucherData['sales_representative_id'] : null;
        } elseif ($existingVoucher !== null) {
            $repId = $existingVoucher->sales_representative_id;
        } else {
            $repId = $subLedgerId ? Customer::whereKey($subLedgerId)->value('sales_representative_id') : null;
            $repId = $repId ? (int) $repId : null;
        }

        if ($repId === null) {
            return [
                'sales_representative_id' => null,
                'commission_rate'         => null,
                'commission_amount'       => 0.00,
            ];
        }

        $rep = SalesRepresentative::withTrashed()->find($repId);
        if (!$rep) {
            return [
                'sales_representative_id' => null,
                'commission_rate'         => null,
                'commission_amount'       => 0.00,
            ];
        }

        if ($existingVoucher && (int) $existingVoucher->sales_representative_id === $repId && $existingVoucher->commission_rate !== null) {
            $rate = (float) $existingVoucher->commission_rate;
        } else {
            $rate = (float) $rep->commission_rate;
        }

        $amount = round((float) ($voucherData['amount'] ?? ($existingVoucher?->amount ?? 0)), 2);
        $commissionAmount = ($rate > 0 && $amount > 0)
            ? round($amount * ($rate / 100), 2)
            : 0.00;

        return [
            'sales_representative_id' => $repId,
            'commission_rate'         => round($rate, 2),
            'commission_amount'       => $commissionAmount,
        ];
    }

    /**
     * توليد القيد المالي المزدوج التلقائي بناءً على القواعد المحاسبية الصارمة للـ Sub-ledgers (صرف أو قبض)
     */
    private function generateJournalEntry(Voucher $voucher): JournalEntry
    {
        $lines = [];

        // عزل وتحديد نوع ومعرف الحساب المساعد للنقدية (خزينة أم بنك) بناءً على طريقة السداد
        $fundSubLedgerType = null;
        $fundSubLedgerId = null;

        if ($voucher->payment_method === 'cash') {
            $fundSubLedgerType = Treasury::class;
            $fundSubLedgerId = $voucher->treasury_id;
        } else {
            $fundSubLedgerType = Bank::class;
            $fundSubLedgerId = $voucher->bank_id;
        }

        if ($voucher->voucher_type === 'payment') {
            /**
             * حالة سند الصرف (Payment Voucher):
             * 1. الطرف المدين (Debit): الحساب الرئيسي الموحد مع الـ Sub-ledger المستهدف (مورد، عميل، مصروف).
             * 2. الطرف الدائن (Credit): حساب النقدية التجميعي الرئيسي مع الـ Sub-ledger الخاص بالخزنة أو البنك الفرعي الصارف.
             */
            $lines[] = [
                'account_id'      => $voucher->account_id,
                'cost_center_id'  => $voucher->cost_center_id,
                'sub_ledger_type' => $voucher->sub_ledger_type,
                'sub_ledger_id'   => $voucher->sub_ledger_id,
                'debit'           => $voucher->amount,
                'credit'          => 0.00,
                'line_notes'      => 'أمر صرف بموجب سند مالي رقم: ' . $voucher->voucher_number . ' - ' . $voucher->notes,
            ];

            $lines[] = [
                'account_id'      => $voucher->fund_account_id,
                'sub_ledger_type' => $fundSubLedgerType,
                'sub_ledger_id'   => $fundSubLedgerId,
                'debit'           => 0.00,
                'credit'          => $voucher->amount,
                'line_notes'      => 'خروج نقدية بموجب سند صرف رقم: ' . $voucher->voucher_number,
            ];
        } else {
            /**
             * حالة سند القبض (Receipt Voucher):
             * 1. الطرف المدين (Debit): حساب النقدية التجميعي الرئيسي مع الـ Sub-ledger الخاص بالخزنة أو البنك الفرعي المستلم.
             * 2. الطرف الدائن (Credit): الحساب الرئيسي الموحد مع الـ Sub-ledger المستهدف (عميل، مورد، مصروف).
             */
            $lines[] = [
                'account_id'      => $voucher->fund_account_id,
                'sub_ledger_type' => $fundSubLedgerType,
                'sub_ledger_id'   => $fundSubLedgerId,
                'debit'           => $voucher->amount,
                'credit'          => 0.00,
                'line_notes'      => 'دخول نقدية بموجب سند قبض رقم: ' . $voucher->voucher_number,
            ];

            $lines[] = [
                'account_id'      => $voucher->account_id,
                'cost_center_id'  => $voucher->cost_center_id,
                'sub_ledger_type' => $voucher->sub_ledger_type,
                'sub_ledger_id'   => $voucher->sub_ledger_id,
                'debit'           => 0.00,
                'credit'          => $voucher->amount,
                'line_notes'      => 'تحصيل مالي بموجب سند رقم: ' . $voucher->voucher_number . ' - ' . $voucher->notes,
            ];

            if (
                $voucher->sub_ledger_type === Customer::class
                && $voucher->sales_representative_id
                && (float) $voucher->commission_amount > 0
            ) {
                $repLedgerAccount = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->firstOrFail();
                $repExpenseAccount = Account::where('code', Account::CODE_SALES_REP_COMMISSIONS)->firstOrFail();
                $commissionAmount = round((float) $voucher->commission_amount, 2);

                $lines[] = [
                    'account_id'      => $repExpenseAccount->id,
                    'cost_center_id'  => $voucher->cost_center_id,
                    'sub_ledger_type' => null,
                    'sub_ledger_id'   => null,
                    'debit'           => $commissionAmount,
                    'credit'          => 0.00,
                    'line_notes'      => 'مصروف عمولة تحصيل مندوب مبيعات لسند قبض رقم: ' . $voucher->voucher_number,
                ];

                $lines[] = [
                    'account_id'      => $repLedgerAccount->id,
                    'sub_ledger_type' => SalesRepresentative::class,
                    'sub_ledger_id'   => $voucher->sales_representative_id,
                    'debit'           => 0.00,
                    'credit'          => $commissionAmount,
                    'line_notes'      => 'استحقاق عمولة تحصيل بموجب سند قبض رقم: ' . $voucher->voucher_number,
                ];
            }
        }

        return $this->journalService->createEntry([
            'entry_number' => $voucher->voucher_number,
            'entry_date'   => Carbon::parse($voucher->voucher_date)->format('Y-m-d'),
            'type'         => 'journal',
            'notes'        => $voucher->notes ?? 'قيد تلقائي مزدوج ناتج عن حركة السندات المالية المطورة',
            'user_id'      => $voucher->user_id,
            'lines'        => $lines
        ]);
    }
}