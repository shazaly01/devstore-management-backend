<?php

namespace App\Services\RepPortal;

use App\Models\Account;
use App\Models\CostCenter;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\SalesRepresentative;
use App\Models\User;
use App\Models\Voucher;
use App\Services\InstallmentService;
use App\Services\VoucherService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * مسودات تحصيل المندوب من الجوال:
 * يُبنى السند كاملاً في الخادم (الحساب، الخزينة/البنك، مركز التكلفة، المندوب) ويُحفظ مسودة
 * بانتظار تأكيد المحاسب، وعند التأكيد تُسدَّد أقساط الفاتورة المستهدفة فقط.
 */
class RepReceiptDraftService
{
    public function __construct(
        protected VoucherService $voucherService,
        protected InstallmentService $installmentService
    ) {
    }

    /**
     * طرق التحصيل المتاحة للمندوب حسب الخزينة والبنك المعيّنين لحسابه
     *
     * @return array{cash: bool, bank: bool, treasury_name: string|null, bank_name: string|null}
     */
    public function collectionMethods(User $user): array
    {
        $user->loadMissing(['treasury:id,name', 'bank:id,name']);

        return [
            'cash'          => $user->scopedTreasuryId() !== null,
            'bank'          => $user->scopedBankId() !== null,
            'treasury_name' => $user->treasury?->name,
            'bank_name'     => $user->bank?->name,
        ];
    }

    /**
     * إنشاء مسودة تحصيل (مع منع التكرار عند إعادة الإرسال بنفس المعرّف)
     *
     * @param  array{uuid: string, customer_id: int, target_sale_id?: int|null, amount: float|string, payment_method: string, notes?: string|null}  $data
     * @return array{voucher: Voucher, created: bool}
     */
    public function create(User $user, SalesRepresentative $rep, array $data): array
    {
        $existing = $this->findExistingByUuid($user, $rep, (string) $data['uuid']);
        if ($existing) {
            return ['voucher' => $existing, 'created' => false];
        }

        try {
            return $this->createDraft($user, $rep, $data);
        } catch (UniqueConstraintViolationException $e) {
            // طلبان متزامنان بنفس المعرّف: يُعاد السند الذي حُفظ أولاً
            $existing = $this->findExistingByUuid($user, $rep, (string) $data['uuid']);
            if ($existing) {
                return ['voucher' => $existing, 'created' => false];
            }

            throw $e;
        }
    }

    /**
     * البحث عن سند سبق حفظه بنفس معرّف الطلب لنفس المندوب والمستخدم
     */
    protected function findExistingByUuid(User $user, SalesRepresentative $rep, string $uuid): ?Voucher
    {
        $existing = Voucher::withTrashed()->where('uuid', $uuid)->first();
        if (!$existing) {
            return null;
        }

        if ((int) $existing->sales_representative_id !== (int) $rep->id || (int) $existing->user_id !== (int) $user->id) {
            throw ValidationException::withMessages(['uuid' => ['معرّف الطلب مستخدم مسبقاً.']]);
        }

        return $existing;
    }

    /**
     * @return array{voucher: Voucher, created: bool}
     */
    protected function createDraft(User $user, SalesRepresentative $rep, array $data): array
    {
        return DB::transaction(function () use ($user, $rep, $data) {
            $customer = $this->resolveRepCustomer($rep, (int) $data['customer_id']);
            $amount = round((float) $data['amount'], 2);
            $targetSale = $this->resolveTargetSale($customer, $data['target_sale_id'] ?? null, $amount);

            $payload = array_merge(
                $this->buildFinancialPayload($user, $customer, $targetSale, (string) $data['payment_method']),
                [
                    'uuid'                    => $data['uuid'],
                    'voucher_type'            => 'receipt',
                    'status'                  => Voucher::STATUS_DRAFT,
                    'source'                  => Voucher::SOURCE_REP_APP,
                    'sales_representative_id' => (int) $rep->id,
                    'sub_ledger_type'         => Customer::class,
                    'sub_ledger_id'           => (int) $customer->id,
                    'target_sale_id'          => $targetSale?->id,
                    'amount'                  => $amount,
                    'voucher_date'            => now(),
                    'notes'                   => $this->buildNotes($rep, $targetSale, $data['notes'] ?? null),
                    'auto_settle_installments' => $this->shouldSettleInstallments($targetSale),
                ]
            );

            $voucher = $this->voucherService->createVoucher($payload, (int) $user->id);

            return ['voucher' => $voucher, 'created' => true];
        });
    }

    /**
     * تعديل مسودة التحصيل قبل تأكيد المحاسب (العميل ثابت)
     *
     * @param  array{target_sale_id?: int|null, amount: float|string, payment_method: string, notes?: string|null}  $data
     */
    public function update(User $user, SalesRepresentative $rep, Voucher $voucher, array $data): Voucher
    {
        return DB::transaction(function () use ($user, $rep, $voucher, $data) {
            /** @var Voucher $locked */
            $locked = Voucher::whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            if (!$locked->isDraft()) {
                throw ValidationException::withMessages(['status' => ['تم تأكيد هذا التحصيل من المحاسب ولا يمكن تعديله.']]);
            }

            $customer = $this->resolveRepCustomer($rep, (int) $locked->sub_ledger_id);
            $amount = round((float) $data['amount'], 2);
            $targetSale = $this->resolveTargetSale($customer, $data['target_sale_id'] ?? null, $amount, (int) $locked->id);

            $payload = array_merge(
                $this->buildFinancialPayload($user, $customer, $targetSale, (string) $data['payment_method']),
                [
                    'status'                   => Voucher::STATUS_DRAFT,
                    'sales_representative_id'  => (int) $rep->id,
                    'target_sale_id'           => $targetSale?->id,
                    'amount'                   => $amount,
                    'notes'                    => $this->buildNotes($rep, $targetSale, $data['notes'] ?? null),
                    'auto_settle_installments' => $this->shouldSettleInstallments($targetSale),
                ]
            );

            return $this->voucherService->updateVoucher($locked, $payload, (int) $user->id);
        });
    }

    /**
     * حذف المندوب لمسودته قبل تأكيدها: حذف نهائي لأنها بلا قيد ولا تسوية أقساط.
     * بذلك يبقى الحذف المؤرشف (SoftDelete) لمسودات المناديب دالاً على إلغائها من الإدارة فقط،
     * فتظهر للمندوب في تحصيلاتي بحالة "ألغاه المحاسب" بدل أن تختفي بصمت.
     */
    public function delete(Voucher $voucher): void
    {
        DB::transaction(function () use ($voucher) {
            /** @var Voucher $locked */
            $locked = Voucher::whereKey($voucher->id)->lockForUpdate()->firstOrFail();

            if (!$locked->isDraft()) {
                throw ValidationException::withMessages(['status' => ['تم تأكيد هذا التحصيل من المحاسب ولا يمكن حذفه.']]);
            }

            $locked->forceDelete();
        });
    }

    /**
     * التحقق من أن العميل مسند للمندوب نفسه
     */
    protected function resolveRepCustomer(SalesRepresentative $rep, int $customerId): Customer
    {
        $customer = Customer::query()->whereKey($customerId)->first();

        if (!$customer || (int) $customer->sales_representative_id !== (int) $rep->id) {
            throw ValidationException::withMessages(['customer_id' => ['هذا العميل غير مسند إليك.']]);
        }

        return $customer;
    }

    /**
     * التحقق من الفاتورة المستهدفة: تخص العميل، معتمدة، والمبلغ لا يتجاوز متبقيها بعد خصم التحصيلات المعلقة عليها.
     * عند تفعيل الأقساط ووجود فواتير مفتوحة للعميل يصبح اختيار الفاتورة إلزامياً منعاً لخلط التحصيل.
     */
    protected function resolveTargetSale(Customer $customer, mixed $targetSaleId, float $amount, ?int $ignoreVoucherId = null): ?Sale
    {
        $installmentsEnabled = $this->installmentService->isEnabled();

        if (empty($targetSaleId)) {
            $hasOpenInvoices = $installmentsEnabled && SaleInstallment::query()
                ->where('customer_id', $customer->id)
                ->unpaid()
                ->whereHas('sale', fn ($q) => $q->confirmed())
                ->exists();

            if ($hasOpenInvoices) {
                throw ValidationException::withMessages([
                    'target_sale_id' => ['هذا العميل عليه فواتير بأقساط مفتوحة. اختر الفاتورة التي حصّلت عنها.'],
                ]);
            }

            return null;
        }

        /** @var Sale|null $sale */
        $sale = Sale::query()->whereKey((int) $targetSaleId)->lockForUpdate()->first();

        if (!$sale || (int) $sale->customer_id !== (int) $customer->id || !$sale->isConfirmed() || $sale->invoice_type !== 'sale') {
            throw ValidationException::withMessages(['target_sale_id' => ['الفاتورة المختارة غير صالحة لهذا العميل.']]);
        }

        if (!$installmentsEnabled || !$sale->installments()->exists()) {
            return $sale;
        }

        $openRemaining = round((float) SaleInstallment::query()
            ->where('sale_id', $sale->id)
            ->unpaid()
            ->sum('remaining_amount'), 2);

        $pendingCollections = round((float) Voucher::query()
            ->draft()
            ->where('voucher_type', 'receipt')
            ->where('target_sale_id', $sale->id)
            ->when($ignoreVoucherId, fn ($q) => $q->whereKeyNot($ignoreVoucherId))
            ->sum('amount'), 2);

        $available = round(max(0.0, $openRemaining - $pendingCollections), 2);

        if ($available <= 0.009) {
            throw ValidationException::withMessages([
                'target_sale_id' => [$pendingCollections > 0
                    ? 'المتبقي على هذه الفاتورة مغطى بتحصيلات بانتظار التأكيد.'
                    : 'هذه الفاتورة مسددة بالكامل.'],
            ]);
        }

        if (($amount - $available) > 0.009) {
            throw ValidationException::withMessages([
                'amount' => ['المتبقي على الفاتورة ' . $sale->invoice_number . ' هو ' . number_format($available, 2) . ' فقط'
                    . ($pendingCollections > 0 ? ' (بعد خصم تحصيلات بانتظار التأكيد).' : '.')],
            ]);
        }

        return $sale;
    }

    /**
     * الحقول المالية المستنتجة: حساب العميل، حساب النقدية، الخزينة أو البنك المعيّن للمندوب، ومركز التكلفة
     *
     * @return array<string, mixed>
     */
    protected function buildFinancialPayload(User $user, Customer $customer, ?Sale $targetSale, string $paymentMethod): array
    {
        $treasuryId = $user->scopedTreasuryId();
        $bankId = $user->scopedBankId();

        if ($paymentMethod === 'cash' && $treasuryId === null) {
            throw ValidationException::withMessages(['payment_method' => ['لم تُحدَّد خزينة لحسابك لاستلام النقد. تواصل مع مدير النظام.']]);
        }
        if ($paymentMethod === 'bank' && $bankId === null) {
            throw ValidationException::withMessages(['payment_method' => ['لم يُحدَّد حساب بنكي لحسابك لاستلام التحويلات. تواصل مع مدير النظام.']]);
        }

        $costCenterId = $targetSale?->cost_center_id
            ? (int) $targetSale->cost_center_id
            : $user->resolveDefaultCostCenterId();

        if ($costCenterId === null && CostCenter::hasActiveLeafCenters()) {
            throw ValidationException::withMessages(['cost_center_id' => ['حسابك غير مربوط بمركز تكلفة. تواصل مع مدير النظام.']]);
        }

        $customerAccountId = $customer->account_id
            ?? Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail()->id;

        $fundAccountId = Account::where('code', $paymentMethod === 'cash' ? Account::CODE_TREASURY : Account::CODE_BANKS)
            ->firstOrFail()
            ->id;

        return [
            'account_id'      => (int) $customerAccountId,
            'cost_center_id'  => $costCenterId,
            'payment_method'  => $paymentMethod,
            'fund_account_id' => (int) $fundAccountId,
            'treasury_id'     => $paymentMethod === 'cash' ? $treasuryId : null,
            'bank_id'         => $paymentMethod === 'bank' ? $bankId : null,
        ];
    }

    /**
     * التسوية على الأقساط عند التأكيد تتم فقط لفاتورة مستهدفة لها جدول أقساط
     */
    protected function shouldSettleInstallments(?Sale $targetSale): bool
    {
        return $targetSale !== null
            && $this->installmentService->isEnabled()
            && $targetSale->installments()->exists();
    }

    /**
     * ملاحظة السند الظاهرة للمحاسب: من حصّل وعن أي فاتورة، ثم ملاحظة المندوب
     */
    protected function buildNotes(SalesRepresentative $rep, ?Sale $targetSale, ?string $repNotes): string
    {
        $base = 'تحصيل المندوب ' . $rep->name
            . ($targetSale ? ' عن فاتورة رقم ' . $targetSale->invoice_number : ' على الحساب');

        $repNotes = trim((string) $repNotes);

        return $repNotes !== '' ? $base . ' - ' . $repNotes : $base;
    }
}
