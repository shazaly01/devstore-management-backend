<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\SaleInstallmentPayment;
use App\Models\Setting;
use App\Models\Voucher;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InstallmentService
{
    /**
     * التحقق من تفعيل نظام جدولة الأقساط في الإعدادات
     */
    public function isEnabled(): bool
    {
        return (bool) Setting::get('sales_enable_installments', false);
    }

    /**
     * حفظ أو تحديث جدول أقساط فاتورة مبيعات آجلة عند الإنشاء أو التعديل
     */
    public function syncSaleInstallments(Sale $sale, ?array $installmentsData): void
    {
        if (!$this->isEnabled() || $sale->invoice_type !== 'sale') {
            return;
        }

        $creditAmount = $this->resolveSaleCreditAmount($sale);
        $hasSubmittedInstallments = is_array($installmentsData) && count($installmentsData) > 0;

        $existingInstallments = SaleInstallment::where('sale_id', $sale->id)
            ->orderBy('installment_number')
            ->lockForUpdate()
            ->get();

        $totalPaidOnSale = round((float) $existingInstallments->sum('paid_amount'), 2);
        $hasPayments = $totalPaidOnSale > 0.009
            || SaleInstallmentPayment::where('sale_id', $sale->id)->exists();

        // حماية الفواتير التي تم تحصيل أقساط أو دفعات جزئية منها
        if ($hasPayments) {
            if (($creditAmount + 0.009) < $totalPaidOnSale) {
                throw ValidationException::withMessages([
                    'grand_total' => [
                        "لا يمكن تخفيض المبلغ الآجل للفاتورة ({$creditAmount}) لأقل من إجمالي الأقساط المحصّلة عليها ({$totalPaidOnSale})؛ يرجى حذف سندات القبض المرتبطة أولاً."
                    ],
                ]);
            }

            if ($hasSubmittedInstallments) {
                $existingSnapshot = $existingInstallments->map(fn (SaleInstallment $inst) => [
                    'due_date' => $inst->due_date?->format('Y-m-d'),
                    'amount'   => round((float) $inst->amount, 2),
                ])->values()->all();

                $incomingSnapshot = collect($installmentsData)->map(fn (array $row) => [
                    'due_date' => Carbon::parse($row['due_date'])->format('Y-m-d'),
                    'amount'   => round((float) $row['amount'], 2),
                ])->values()->all();

                if ($existingSnapshot !== $incomingSnapshot) {
                    throw ValidationException::withMessages([
                        'installments' => [
                            'لا يمكن تعديل جدول أقساط هذه الفاتورة بعد تسجيل سندات قبض عليها؛ يرجى حذف سندات القبض المرتبطة أولاً.'
                        ],
                    ]);
                }
            } elseif ($existingInstallments->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'installments' => [
                        'لا يمكن إلغاء جدولة أقساط هذه الفاتورة لوجود سندات قبض مسجلة عليها.'
                    ],
                ]);
            }

            return;
        }

        // في حال عدم وجود أي مدفوعات سابقة، نمسح الجدول السابق وننشئ الجدول الجديد (إن وُجد)
        if ($existingInstallments->isNotEmpty()) {
            SaleInstallment::where('sale_id', $sale->id)->forceDelete();
        }

        if (!$hasSubmittedInstallments || $creditAmount <= 0.009) {
            return;
        }

        foreach (array_values($installmentsData) as $index => $row) {
            $seq = $index + 1;
            $amount = round((float) $row['amount'], 2);
            $label = !empty($row['label']) ? trim((string) $row['label']) : "Pay {$seq}";

            SaleInstallment::create([
                'sale_id'            => $sale->id,
                'customer_id'        => $sale->customer_id,
                'installment_number' => $seq,
                'label'              => $label,
                'due_date'           => Carbon::parse($row['due_date'])->toDateString(),
                'amount'             => $amount,
                'paid_amount'        => 0.00,
                'returned_amount'    => 0.00,
                'remaining_amount'   => $amount,
                'status'             => SaleInstallment::STATUS_PENDING,
                'paid_at'            => null,
                'notes'              => $row['notes'] ?? null,
            ]);
        }

        // في حال وجود مرتجعات آجلة سابقة على هذه الفاتورة الأم، نعيد احتساب أثرها على الأقساط الجديدة
        $this->recalculateSaleReturnsOnInstallments($sale);
    }

    /**
     * التحقق من عدم وجود أقساط مسدّدة قبل حذف فاتورة مبيعات وتنظيف الأقساط غير المسدّدة
     */
    public function assertSaleCanBeDeletedAndCleanup(Sale $sale): void
    {
        if ($sale->invoice_type !== 'sale') {
            return;
        }

        $paidPayments = SaleInstallmentPayment::with('voucher')
            ->where('sale_id', $sale->id)
            ->get();

        if ($paidPayments->isNotEmpty()) {
            $voucherNumbers = $paidPayments
                ->map(fn ($p) => $p->voucher?->voucher_number)
                ->filter()
                ->unique()
                ->implode('، ');

            $refText = $voucherNumbers ? " ({$voucherNumbers})" : '';

            throw ValidationException::withMessages([
                'sale' => [
                    "لا يمكن حذف فاتورة المبيعات ({$sale->invoice_number}) لوجود سندات قبض مرتبطة بأقساطها{$refText}؛ يرجى حذف سندات القبض أولاً."
                ],
            ]);
        }

        SaleInstallment::where('sale_id', $sale->id)->delete();
    }

    /**
     * تحصيل قسط محدد (أو توزيع الفائض تلقائياً على الأقساط التالية للعميل)
     * وتوليد سند قبض رسمي وقيد يومية مزدوج في الخلفية عبر VoucherService
     *
     * @return array{installment: SaleInstallment, voucher: Voucher, settled_installments_count: int}
     */
    public function collectInstallment(SaleInstallment $installment, array $data, int $userId): array
    {
        return DB::transaction(function () use ($installment, $data, $userId) {
            /** @var SaleInstallment $lockedInstallment */
            $lockedInstallment = SaleInstallment::with(['sale', 'customer'])
                ->whereKey($installment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $payableStatuses = [
                SaleInstallment::STATUS_PENDING,
                SaleInstallment::STATUS_PARTIAL,
            ];

            if (!in_array($lockedInstallment->status, $payableStatuses, true) || (float) $lockedInstallment->remaining_amount <= 0.009) {
                throw ValidationException::withMessages([
                    'installment' => ['هذا القسط مسدّد بالكامل أو ملغي ولا يمكن تحصيل مبالغ إضافية عليه.'],
                ]);
            }

            $amountToCollect = round((float) $data['amount'], 2);
            $paymentDate = Carbon::parse($data['payment_date'])->toDateString();
            $distributeExcess = (bool) ($data['distribute_excess'] ?? false);

            // تجهيز الحسابات التجميعية للسند المالي
            $customer = $lockedInstallment->customer;
            $customerAccountId = $customer?->account_id
                ?? Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail()->id;

            $fundAccountCode = $data['payment_method'] === 'cash'
                ? Account::CODE_TREASURY
                : Account::CODE_BANKS;
            $fundAccountId = Account::where('code', $fundAccountCode)->firstOrFail()->id;

            $invoiceNumber = $lockedInstallment->sale?->invoice_number ?? "#{$lockedInstallment->sale_id}";
            $defaultNote = "تحصيل {$lockedInstallment->label} من فاتورة المبيعات رقم {$invoiceNumber}";
            $notes = !empty($data['notes']) ? trim((string) $data['notes']) : $defaultNote;

            // إنشاء سند القبض والقيد المحاسبي عبر VoucherService المعتمد
            /** @var VoucherService $voucherService */
            $voucherService = app(VoucherService::class);
            $voucherPayload = [
                'voucher_type'                     => 'receipt',
                'account_id'                       => $customerAccountId,
                'cost_center_id'                   => $lockedInstallment->sale?->cost_center_id,
                'sub_ledger_type'                  => Customer::class,
                'sub_ledger_id'                    => $lockedInstallment->customer_id,
                'payment_method'                   => $data['payment_method'],
                'fund_account_id'                  => $fundAccountId,
                'treasury_id'                      => $data['payment_method'] === 'cash' ? ($data['treasury_id'] ?? null) : null,
                'bank_id'                          => $data['payment_method'] === 'bank' ? ($data['bank_id'] ?? null) : null,
                'amount'                           => $amountToCollect,
                'voucher_date'                     => $paymentDate,
                'notes'                            => $notes,
                'skip_auto_installment_settlement' => true,
            ];

            if (Setting::get('sales_enable_representatives', false)) {
                $voucherPayload['sales_representative_id'] = array_key_exists('sales_representative_id', $data)
                    ? ($data['sales_representative_id'] ? (int) $data['sales_representative_id'] : null)
                    : ($lockedInstallment->sale?->sales_representative_id ?? $customer?->sales_representative_id);
            }

            $voucher = $voucherService->createVoucher($voucherPayload, $userId);

            // بناء قائمة الأقساط المستهدفة بالتسوية (القسط المحدد أولاً ثم الأقساط التالية عند تفعيل توزيع الفائض)
            $targetInstallments = collect([$lockedInstallment]);

            if ($distributeExcess && ($amountToCollect - (float) $lockedInstallment->remaining_amount) > 0.009) {
                $scopeCostCenterId = $lockedInstallment->sale?->cost_center_id ? (int) $lockedInstallment->sale->cost_center_id : null;
                $nextInstallments = SaleInstallment::where('customer_id', $lockedInstallment->customer_id)
                    ->where('id', '!=', $lockedInstallment->id)
                    ->when($scopeCostCenterId, fn ($q) => $q->whereHas('sale', fn ($sq) => $sq->where('cost_center_id', $scopeCostCenterId)))
                    ->unpaid()
                    ->orderBy('due_date')
                    ->orderBy('sale_id')
                    ->orderBy('installment_number')
                    ->lockForUpdate()
                    ->get();

                $targetInstallments = $targetInstallments->concat($nextInstallments);
            }

            $remainingToAllocate = $amountToCollect;
            $settledCount = 0;

            foreach ($targetInstallments as $target) {
                if ($remainingToAllocate <= 0.009) {
                    break;
                }

                $targetRemaining = round((float) $target->remaining_amount, 2);
                if ($targetRemaining <= 0.009) {
                    continue;
                }

                $allocated = round(min($remainingToAllocate, $targetRemaining), 2);
                $this->applyPaymentToInstallment($target, $voucher, $allocated, $paymentDate, $notes);

                $remainingToAllocate = round(max(0.0, $remainingToAllocate - $allocated), 2);
                $settledCount++;
            }

            if ($remainingToAllocate > 0.009) {
                throw ValidationException::withMessages([
                    'amount' => [
                        'المبلغ المحصّل يتجاوز إجمالي الأقساط المفتوحة المتاحة للتوزيع.'
                    ],
                ]);
            }

            $lockedInstallment->refresh()->load(['sale', 'customer', 'payments.voucher']);
            $voucher->load(['account', 'salesRepresentative', 'fundAccount', 'treasury', 'bank', 'user', 'installmentPayments.installment', 'installmentPayments.sale']);

            return [
                'installment'                => $lockedInstallment,
                'voucher'                    => $voucher,
                'settled_installments_count' => $settledCount,
            ];
        });
    }

    /**
     * تسوية أقساط العميل تلقائياً (الأقدم استحقاقاً فالأحدث FIFO) عند إنشاء سند قبض من شاشة السندات
     */
    public function autoSettleFromReceiptVoucher(Voucher $voucher): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        if ($voucher->voucher_type !== 'receipt'
            || $voucher->sub_ledger_type !== Customer::class
            || empty($voucher->sub_ledger_id)) {
            return;
        }

        $remainingToAllocate = round((float) $voucher->amount, 2);
        if ($remainingToAllocate <= 0.009) {
            return;
        }

        $paymentDate = $voucher->voucher_date
            ? Carbon::parse($voucher->voucher_date)->toDateString()
            : Carbon::today()->toDateString();

        // سند مستهدف لفاتورة محددة (تحصيل المندوب): يُسدَّد من أقساط هذه الفاتورة فقط دون التوزيع على غيرها
        if (!empty($voucher->target_sale_id)) {
            $this->settleTargetSaleFromReceiptVoucher($voucher, $remainingToAllocate, $paymentDate);

            return;
        }

        $openInstallments = SaleInstallment::where('customer_id', (int) $voucher->sub_ledger_id)
            ->when($voucher->cost_center_id, fn ($q) => $q->whereHas('sale', fn ($sq) => $sq->where('cost_center_id', (int) $voucher->cost_center_id)))
            ->unpaid()
            ->orderBy('due_date')
            ->orderBy('sale_id')
            ->orderBy('installment_number')
            ->lockForUpdate()
            ->get();

        foreach ($openInstallments as $installment) {
            if ($remainingToAllocate <= 0.009) {
                break;
            }

            $instRemaining = round((float) $installment->remaining_amount, 2);
            if ($instRemaining <= 0.009) {
                continue;
            }

            $allocated = round(min($remainingToAllocate, $instRemaining), 2);
            $this->applyPaymentToInstallment(
                $installment,
                $voucher,
                $allocated,
                $paymentDate,
                $voucher->notes
            );

            $remainingToAllocate = round(max(0.0, $remainingToAllocate - $allocated), 2);
        }
    }

    /**
     * تسوية سند قبض مستهدف لفاتورة محددة: أقساط الفاتورة نفسها فقط (الأقدم استحقاقاً أولاً)،
     * مع رفض أي مبلغ يتجاوز متبقيها حتى لا يختلط التحصيل بين الفواتير ويبقى تتبع التأخير دقيقاً.
     * الفاتورة التي لا تملك جدول أقساط تبقى مرجعاً توضيحياً فقط (القيد يتم على رصيد العميل).
     */
    protected function settleTargetSaleFromReceiptVoucher(Voucher $voucher, float $amount, string $paymentDate): void
    {
        $sale = Sale::query()->whereKey((int) $voucher->target_sale_id)->first();

        if (!$sale || (int) $sale->customer_id !== (int) $voucher->sub_ledger_id) {
            throw ValidationException::withMessages([
                'target_sale_id' => ['الفاتورة المستهدفة بالتحصيل غير موجودة أو لا تخص هذا العميل.'],
            ]);
        }

        $saleInstallments = SaleInstallment::where('sale_id', $sale->id)
            ->orderBy('due_date')
            ->orderBy('installment_number')
            ->lockForUpdate()
            ->get();

        if ($saleInstallments->isEmpty()) {
            return;
        }

        $openInstallments = $saleInstallments->filter(
            fn (SaleInstallment $installment) => in_array($installment->status, [SaleInstallment::STATUS_PENDING, SaleInstallment::STATUS_PARTIAL], true)
                && (float) $installment->remaining_amount > 0.009
        );
        $openTotal = round((float) $openInstallments->sum('remaining_amount'), 2);

        if (($amount - $openTotal) > 0.009) {
            throw ValidationException::withMessages([
                'amount' => [
                    'المتبقي على الفاتورة رقم ' . $sale->invoice_number . ' الآن ' . number_format($openTotal, 2)
                    . ' فقط، ومبلغ السند ' . number_format($amount, 2) . '. عدّل المبلغ أو الفاتورة قبل التأكيد.',
                ],
            ]);
        }

        $remainingToAllocate = $amount;
        foreach ($openInstallments as $installment) {
            if ($remainingToAllocate <= 0.009) {
                break;
            }

            $allocated = round(min($remainingToAllocate, (float) $installment->remaining_amount), 2);
            $this->applyPaymentToInstallment($installment, $voucher, $allocated, $paymentDate, $voucher->notes);
            $remainingToAllocate = round(max(0.0, $remainingToAllocate - $allocated), 2);
        }
    }

    /**
     * عكس تسويات الأقساط المرتبطة بسند قبض عند تعديله أو حذفه
     */
    public function reverseVoucherPayments(Voucher $voucher): void
    {
        $payments = SaleInstallmentPayment::where('voucher_id', $voucher->id)
            ->lockForUpdate()
            ->get();

        if ($payments->isEmpty()) {
            return;
        }

        foreach ($payments as $payment) {
            /** @var SaleInstallment|null $installment */
            $installment = SaleInstallment::whereKey($payment->sale_installment_id)
                ->lockForUpdate()
                ->first();

            if ($installment) {
                $newPaidAmount = round(max(0.0, (float) $installment->paid_amount - (float) $payment->amount), 2);
                $newRemainingAmount = round(
                    max(0.0, (float) $installment->amount - $newPaidAmount - (float) $installment->returned_amount),
                    2
                );

                $newStatus = $this->determineInstallmentStatus(
                    (float) $installment->amount,
                    $newPaidAmount,
                    (float) $installment->returned_amount,
                    $newRemainingAmount
                );

                $installment->update([
                    'paid_amount'      => $newPaidAmount,
                    'remaining_amount' => $newRemainingAmount,
                    'status'           => $newStatus,
                    'paid_at'          => $newStatus === SaleInstallment::STATUS_PAID ? $installment->paid_at : null,
                ]);
            }

            $payment->forceDelete();
        }
    }

    /**
     * إعادة احتساب أثر مرتجعات المبيعات الآجلة على أقساط الفاتورة الأصلية بالخصم العكسي (LIFO)
     * يضمن دقة تامة عند إنشاء مرتجع آجل أو تعديله أو حذفه
     */
    public function recalculateSaleReturnsOnInstallments(Sale $parentSale): void
    {
        if (!$this->isEnabled() || $parentSale->invoice_type !== 'sale') {
            return;
        }

        $installments = SaleInstallment::where('sale_id', $parentSale->id)
            ->orderByDesc('installment_number')
            ->lockForUpdate()
            ->get();

        if ($installments->isEmpty()) {
            return;
        }

        // إجمالي المرتجعات الآجلة القائمة على الفاتورة الأم
        $totalCreditReturns = round((float) Sale::where('parent_id', $parentSale->id)
            ->where('invoice_type', 'return')
            ->where('payment_type', 'credit')
            ->sum('grand_total'), 2);

        $remainingReturnPool = $totalCreditReturns;

        // التوزيع العكسي بدءاً من القسط الأخير (LIFO)
        foreach ($installments as $installment) {
            $maxAbsorbableByReturn = round(
                max(0.0, (float) $installment->amount - (float) $installment->paid_amount),
                2
            );

            $returnedForThisInstallment = round(min($remainingReturnPool, $maxAbsorbableByReturn), 2);
            $remainingReturnPool = round(max(0.0, $remainingReturnPool - $returnedForThisInstallment), 2);

            $newRemaining = round(
                max(0.0, (float) $installment->amount - (float) $installment->paid_amount - $returnedForThisInstallment),
                2
            );

            $newStatus = $this->determineInstallmentStatus(
                (float) $installment->amount,
                (float) $installment->paid_amount,
                $returnedForThisInstallment,
                $newRemaining
            );

            $installment->update([
                'returned_amount'  => $returnedForThisInstallment,
                'remaining_amount' => $newRemaining,
                'status'           => $newStatus,
                'paid_at'          => $newStatus === SaleInstallment::STATUS_PAID
                    ? ($installment->paid_at ?? Carbon::now())
                    : null,
            ]);
        }
    }

    /**
     * تحميل الفاتورة مع مجموع تحصيلات المناديب المستهدفة لها والتي لم يعتمدها المحاسب بعد،
     * لتظهر شارة "تحصيل مندوب بانتظار الاعتماد" في شاشة السدادات والأقساط ومنع التحصيل المزدوج
     *
     * @return array<string, \Closure>
     */
    protected function saleWithPendingRepCollections(): array
    {
        return [
            'sale' => fn ($q) => $q->withSum(
                ['targetedVouchers as pending_rep_collection_amount' => fn ($vq) => $vq->draft()->where('voucher_type', 'receipt')],
                'amount'
            ),
        ];
    }

    /**
     * جلب قائمة الأقساط مقسمة صفحات حسب التبويب والفلاتر (اليوم، المتأخرات، القادمة، المسددة جزئياً، المسددة، الكل)
     */
    public function getPaginatedInstallments(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $today = Carbon::today()->toDateString();
        $tab = $filters['tab'] ?? 'today';

        $query = SaleInstallment::with(array_merge($this->saleWithPendingRepCollections(), ['customer', 'payments.voucher']));

        if (!empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }

        if (!empty($filters['sale_id'])) {
            $query->where('sale_id', (int) $filters['sale_id']);
        }

        if (!empty($filters['cost_center_id'])) {
            $ccId = (int) $filters['cost_center_id'];
            $query->whereHas('sale', fn ($sq) => $sq->where('cost_center_id', $ccId));
        }

        if (!empty($filters['store_id'])) {
            $storeId = (int) $filters['store_id'];
            $query->whereHas('sale', fn ($sq) => $sq->where('store_id', $storeId));
        }

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('label', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    })
                    ->orWhereHas('sale', function ($sq) use ($search) {
                        $sq->where('invoice_number', 'like', "%{$search}%");
                    });
            });
        }

        switch ($tab) {
            case 'today':
                $query->dueToday($today)
                    ->orderBy('customer_id')
                    ->orderBy('installment_number');
                break;

            case 'overdue':
                $query->overdue($today)
                    ->orderBy('due_date')
                    ->orderBy('customer_id')
                    ->orderBy('installment_number');
                break;

            case 'upcoming':
                $fromDate = !empty($filters['from_date'])
                    ? Carbon::parse($filters['from_date'])->toDateString()
                    : Carbon::tomorrow()->toDateString();
                $toDate = !empty($filters['to_date'])
                    ? Carbon::parse($filters['to_date'])->toDateString()
                    : null;

                $query->unpaid()->whereDate('due_date', '>=', $fromDate);
                if ($toDate !== null) {
                    $query->whereDate('due_date', '<=', $toDate);
                }

                $query->orderBy('due_date')
                    ->orderBy('customer_id')
                    ->orderBy('installment_number');
                break;

            case 'partial':
                $query->where('status', SaleInstallment::STATUS_PARTIAL)
                    ->orderBy('due_date')
                    ->orderBy('customer_id')
                    ->orderBy('installment_number');
                break;

            case 'paid':
                $query->where('status', SaleInstallment::STATUS_PAID);
                if (!empty($filters['from_date'])) {
                    $query->whereDate('paid_at', '>=', Carbon::parse($filters['from_date'])->toDateString());
                }
                if (!empty($filters['to_date'])) {
                    $query->whereDate('paid_at', '<=', Carbon::parse($filters['to_date'])->toDateString());
                }
                $query->orderByDesc('paid_at')->orderByDesc('id');
                break;

            case 'all':
            default:
                $query->where('status', '!=', SaleInstallment::STATUS_CANCELLED);
                if (!empty($filters['from_date'])) {
                    $query->whereDate('due_date', '>=', Carbon::parse($filters['from_date'])->toDateString());
                }
                if (!empty($filters['to_date'])) {
                    $query->whereDate('due_date', '<=', Carbon::parse($filters['to_date'])->toDateString());
                }
                $query->orderBy('due_date')->orderBy('installment_number');
                break;
        }

        return $query->paginate($perPage);
    }

    /**
     * جلب ملخص بطاقات المؤشرات السريعة لشاشة السدادات والمستحقات
     */
    public function getDashboardSummary(?string $date = null, ?int $costCenterId = null, ?int $storeId = null): array
    {
        $today = $date ? Carbon::parse($date)->toDateString() : Carbon::today()->toDateString();
        $next7DaysEnd = Carbon::parse($today)->addDays(7)->toDateString();

        $scopeSale = function ($query) use ($costCenterId, $storeId) {
            if ($costCenterId || $storeId) {
                $query->whereHas('sale', function ($sq) use ($costCenterId, $storeId) {
                    if ($costCenterId) {
                        $sq->where('cost_center_id', $costCenterId);
                    }
                    if ($storeId) {
                        $sq->where('store_id', $storeId);
                    }
                });
            }
            return $query;
        };

        $todayQuery = $scopeSale(SaleInstallment::dueToday($today));
        $overdueQuery = $scopeSale(SaleInstallment::overdue($today));
        $next7DaysQuery = $scopeSale(SaleInstallment::upcoming($today, $next7DaysEnd));
        $partialQuery = $scopeSale(SaleInstallment::where('status', SaleInstallment::STATUS_PARTIAL));
        $totalOpenQuery = $scopeSale(SaleInstallment::unpaid());

        return [
            'date'               => $today,
            'today_count'        => (int) (clone $todayQuery)->count(),
            'today_amount'       => round((float) (clone $todayQuery)->sum('remaining_amount'), 2),
            'overdue_count'      => (int) (clone $overdueQuery)->count(),
            'overdue_amount'     => round((float) (clone $overdueQuery)->sum('remaining_amount'), 2),
            'next_7_days_count'  => (int) (clone $next7DaysQuery)->count(),
            'next_7_days_amount' => round((float) (clone $next7DaysQuery)->sum('remaining_amount'), 2),
            'partial_count'      => (int) (clone $partialQuery)->count(),
            'partial_amount'     => round((float) (clone $partialQuery)->sum('remaining_amount'), 2),
            'total_open_count'   => (int) (clone $totalOpenQuery)->count(),
            'total_open_amount'  => round((float) (clone $totalOpenQuery)->sum('remaining_amount'), 2),
        ];
    }

    /**
     * تقرير المديونيات الأسبوعي المجمّع لكل عميل في سطر واحد (تقرير يوم السبت)
     */
    public function getWeeklyDebtReport(array $filters = []): array
    {
        $today = Carbon::today();
        $todayStr = $today->toDateString();
        $weekEndStr = $today->copy()->addDays(7)->toDateString();

        $query = SaleInstallment::with(array_merge(['customer'], $this->saleWithPendingRepCollections(), ['payments.voucher']))
            ->unpaid()
            ->orderBy('due_date')
            ->orderBy('installment_number');

        if (!empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }

        $isScoped = !empty($filters['cost_center_id']) || !empty($filters['store_id']);
        if (!empty($filters['cost_center_id'])) {
            $ccId = (int) $filters['cost_center_id'];
            $query->whereHas('sale', fn ($sq) => $sq->where('cost_center_id', $ccId));
        }

        if (!empty($filters['store_id'])) {
            $storeId = (int) $filters['store_id'];
            $query->whereHas('sale', fn ($sq) => $sq->where('store_id', $storeId));
        }

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->whereHas('customer', function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $openInstallments = $query->get();

        $groupedByCustomer = $openInstallments->groupBy('customer_id')->map(function (Collection $items) use ($todayStr, $weekEndStr, $isScoped) {
            /** @var SaleInstallment $first */
            $first = $items->first();
            $customer = $first->customer;

            $overdueAmount = 0.0;
            $dueTodayAmount = 0.0;
            $dueThisWeekAmount = 0.0;
            $futureAmount = 0.0;
            $totalScheduledDebt = 0.0;

            foreach ($items as $inst) {
                $rem = round((float) $inst->remaining_amount, 2);
                $dueStr = $inst->due_date->toDateString();
                $totalScheduledDebt += $rem;

                if ($dueStr < $todayStr) {
                    $overdueAmount += $rem;
                } elseif ($dueStr === $todayStr) {
                    $dueTodayAmount += $rem;
                    $dueThisWeekAmount += $rem;
                } elseif ($dueStr <= $weekEndStr) {
                    $dueThisWeekAmount += $rem;
                } else {
                    $futureAmount += $rem;
                }
            }

            return [
                'customer_id'          => $first->customer_id,
                'customer_name'        => $customer->name ?? "عميل #{$first->customer_id}",
                'customer_phone'       => $customer->phone ?? null,
                'current_balance'      => ($customer && !$isScoped) ? round((float) $customer->current_balance, 2) : null,
                'invoices_count'       => $items->pluck('sale_id')->unique()->count(),
                'installments_count'   => $items->count(),
                'overdue_amount'       => round($overdueAmount, 2),
                'due_today_amount'     => round($dueTodayAmount, 2),
                'due_this_week_amount' => round($dueThisWeekAmount, 2),
                'future_amount'        => round($futureAmount, 2),
                'total_scheduled_debt' => round($totalScheduledDebt, 2),
                'next_due_date'        => $first->due_date?->format('Y-m-d'),
                'installments'         => $items->map(fn (SaleInstallment $inst) => [
                    'id'               => $inst->id,
                    'sale_id'          => $inst->sale_id,
                    'invoice_number'   => $inst->sale->invoice_number ?? null,
                    'label'            => $inst->label,
                    'due_date'         => $inst->due_date?->format('Y-m-d'),
                    'amount'           => (float) $inst->amount,
                    'paid_amount'      => (float) $inst->paid_amount,
                    'returned_amount'  => (float) $inst->returned_amount,
                    'remaining_amount' => (float) $inst->remaining_amount,
                    'status'           => $inst->status,
                    'status_label'     => $inst->status_label,
                    'is_overdue'       => $inst->is_overdue,
                    'overdue_days'     => $inst->overdue_days,
                    'pending_rep_collection_amount' => round((float) ($inst->sale?->pending_rep_collection_amount ?? 0), 2),
                    'payments'         => $inst->payments->map(fn ($payment) => [
                        'id'             => $payment->id,
                        'voucher_id'     => $payment->voucher_id,
                        'voucher_number' => $payment->voucher->voucher_number ?? null,
                        'amount'         => (float) $payment->amount,
                        'payment_date'   => $payment->payment_date?->format('Y-m-d'),
                        'notes'          => $payment->notes,
                    ])->values(),
                ])->values(),
            ];
        })->sortByDesc('total_scheduled_debt')->values();

        return [
            'report_date' => $todayStr,
            'week_end'    => $weekEndStr,
            'totals'      => [
                'customers_count'      => $groupedByCustomer->count(),
                'overdue_amount'       => round((float) $groupedByCustomer->sum('overdue_amount'), 2),
                'due_today_amount'     => round((float) $groupedByCustomer->sum('due_today_amount'), 2),
                'due_this_week_amount' => round((float) $groupedByCustomer->sum('due_this_week_amount'), 2),
                'future_amount'        => round((float) $groupedByCustomer->sum('future_amount'), 2),
                'total_scheduled_debt' => round((float) $groupedByCustomer->sum('total_scheduled_debt'), 2),
            ],
            'customers'   => $groupedByCustomer,
        ];
    }

    /**
     * تسجيل دفعة على قسط محدد وتحديث أرصدته وحالته
     */
    protected function applyPaymentToInstallment(
        SaleInstallment $installment,
        Voucher $voucher,
        float $amount,
        string $paymentDate,
        ?string $notes = null
    ): SaleInstallmentPayment {
        $payment = SaleInstallmentPayment::create([
            'sale_installment_id' => $installment->id,
            'voucher_id'          => $voucher->id,
            'sale_id'             => $installment->sale_id,
            'customer_id'         => $installment->customer_id,
            'amount'              => $amount,
            'payment_date'        => $paymentDate,
            'notes'               => $notes,
        ]);

        $newPaidAmount = round((float) $installment->paid_amount + $amount, 2);
        $newRemainingAmount = round(
            max(0.0, (float) $installment->amount - $newPaidAmount - (float) $installment->returned_amount),
            2
        );

        $newStatus = $this->determineInstallmentStatus(
            (float) $installment->amount,
            $newPaidAmount,
            (float) $installment->returned_amount,
            $newRemainingAmount
        );

        $installment->update([
            'paid_amount'      => $newPaidAmount,
            'remaining_amount' => $newRemainingAmount,
            'status'           => $newStatus,
            'paid_at'          => $newStatus === SaleInstallment::STATUS_PAID ? Carbon::now() : null,
        ]);

        return $payment;
    }

    /**
     * احتساب المبلغ الآجل المتبقي على الفاتورة بدقة
     */
    protected function resolveSaleCreditAmount(Sale $sale): float
    {
        $grandTotal = round((float) $sale->grand_total, 2);

        if ($sale->cash_amount !== null || $sale->bank_amount !== null) {
            $cashAmount = round((float) ($sale->cash_amount ?? 0), 2);
            $bankAmount = round((float) ($sale->bank_amount ?? 0), 2);
            return round(max(0.0, $grandTotal - $cashAmount - $bankAmount), 2);
        }

        return $sale->payment_type === 'credit' ? $grandTotal : 0.0;
    }

    /**
     * تحديد حالة القسط المحاسبية بناءً على المدفوع والمرتجع والمتبقي
     */
    protected function determineInstallmentStatus(
        float $amount,
        float $paidAmount,
        float $returnedAmount,
        float $remainingAmount
    ): string {
        if ($remainingAmount <= 0.009) {
            if ($paidAmount <= 0.009 && ($returnedAmount + 0.009) >= $amount) {
                return SaleInstallment::STATUS_CANCELLED;
            }
            return SaleInstallment::STATUS_PAID;
        }

        if ($paidAmount > 0.009) {
            return SaleInstallment::STATUS_PARTIAL;
        }

        return SaleInstallment::STATUS_PENDING;
    }
}