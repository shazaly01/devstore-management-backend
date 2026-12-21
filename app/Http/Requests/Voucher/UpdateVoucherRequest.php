<?php

namespace App\Http\Requests\Voucher;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use App\Models\Account;
use App\Models\CostCenter;
use App\Models\SalesRepresentative;
use App\Models\Setting;
use App\Models\User;
use App\Models\Voucher;

class UpdateVoucherRequest extends FormRequest
{
    /**
     * التحقق من صلاحية المستخدم لتعديل السند المالي والتحقق من صلاحية الاعتماد عند تحويل المسودة إلى مؤكدة
     */
    public function authorize(): bool
    {
        $voucher = $this->route('voucher');
        $user = $this->user();
        $targetType = $this->input('voucher_type');

        if (!$voucher) {
            return false;
        }

        $safeTargetType = ($targetType !== null && in_array($targetType, ['payment', 'receipt'], true))
            ? $targetType
            : null;

        if (!$user->can('update', [$voucher, $safeTargetType])) {
            return false;
        }

        if ($voucher->isDraft() && $this->input('status') === Voucher::STATUS_CONFIRMED) {
            return $user->can('confirm', [$voucher, $safeTargetType]);
        }

        return true;
    }

    /**
     * اعتراض البيانات قبل الفحص لحل مشكلة الحسابات المساعدة وتحويلها إلى كلاسات كاملة عند التعديل
     */
    protected function prepareForValidation()
    {
        $typeMap = [
            'customer' => \App\Models\Customer::class,
            'client'   => \App\Models\Customer::class,
            'supplier' => \App\Models\Supplier::class,
            'treasury' => \App\Models\Treasury::class,
            'bank'     => \App\Models\Bank::class,
            'expense'  => \App\Models\Expense::class,
            'user'                 => \App\Models\User::class,
            'designer'             => \App\Models\User::class,
            'sales_representative' => \App\Models\SalesRepresentative::class,
            'sales_rep'            => \App\Models\SalesRepresentative::class,
            'representative'       => \App\Models\SalesRepresentative::class,
            'employee'             => \App\Models\Employee::class,
        ];

        $subLedgerType = $this->input('sub_ledger_type');

        // ترجمة النص المختصر إلى الاسم الكامل للكلاس إذا وجد في مصفوفة المطابقة
        if (array_key_exists($subLedgerType, $typeMap)) {
            $subLedgerType = $typeMap[$subLedgerType];
            $this->merge([
                'sub_ledger_type' => $subLedgerType,
            ]);
        }

        // إذا كان نوع الحساب المساعد مصمم أو موظف، نقوم بدمج معرف حسابه التجميعي آلياً
        if ($subLedgerType === \App\Models\User::class) {
            $account = Account::where('code', Account::CODE_DESIGNERS_LEDGER)->first();

            $this->merge([
                'account_id' => $account ? $account->id : $this->input('account_id'),
            ]);
        }

        // إذا كان نوع الحساب المساعد بنك، نقوم بدمج معرف حسابه التجميعي الرئيسي آلياً
        if ($subLedgerType === \App\Models\Bank::class) {
            $account = Account::where('code', Account::CODE_BANKS)->first();

            $this->merge([
                'account_id' => $account ? $account->id : $this->input('account_id'),
            ]);
        }

        // إذا كان نوع الحساب المساعد خزينة، نقوم بدمج معرف حسابه التجميعي الرئيسي آلياً
        if ($subLedgerType === \App\Models\Treasury::class) {
            $account = Account::where('code', Account::CODE_TREASURY)->first();

            $this->merge([
                'account_id' => $account ? $account->id : $this->input('account_id'),
            ]);
        }

        // إذا كان نوع الحساب المساعد مندوب مبيعات، نقوم بدمج معرف حسابه التجميعي الرئيسي (2105) آلياً
        if ($subLedgerType === \App\Models\SalesRepresentative::class) {
            $account = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->first();

            $this->merge([
                'account_id' => $account ? $account->id : $this->input('account_id'),
            ]);
        }

        // إذا كان نوع الحساب المساعد موظفاً، نقوم بدمج معرف حسابه التجميعي الرئيسي (2104) آلياً
        if ($subLedgerType === \App\Models\Employee::class) {
            $account = Account::where('code', Account::CODE_EMPLOYEE_PAYROLL)->first();

            $this->merge([
                'account_id' => $account ? $account->id : $this->input('account_id'),
            ]);
        }

        // تثبيت مركز التكلفة والخزينة والبنك تلقائياً لموظف الفرع المقيّد بها
        $user = $this->user();
        if (!$user) {
            return;
        }

        $overrides = [];

        if ($user->scopedCostCenterId()) {
            $overrides['cost_center_id'] = $user->resolveDefaultCostCenterId();
        }

        if ($user->scopedTreasuryId() && ($this->input('payment_method') === 'cash' || $this->filled('treasury_id'))) {
            $overrides['treasury_id'] = $user->scopedTreasuryId();
        }

        if ($user->scopedBankId() && ($this->input('payment_method') === 'bank' || $this->filled('bank_id'))) {
            $overrides['bank_id'] = $user->scopedBankId();
        }

        if (!empty($overrides)) {
            $this->merge($overrides);
        }
    }

    /**
     * قواعد التحقق الصارمة لتعديل سندات الصرف والقبض
     */
    public function rules(): array
    {
        $voucher = $this->route('voucher');
        $allowedStatuses = ($voucher && $voucher->isConfirmed())
            ? [Voucher::STATUS_CONFIRMED]
            : [Voucher::STATUS_DRAFT, Voucher::STATUS_CONFIRMED];

        return [
            'voucher_type'    => ['required', Rule::in(['payment', 'receipt'])],
            'status'          => ['nullable', Rule::in($allowedStatuses)],
            'account_id'              => ['required', 'exists:accounts,id'],
            'cost_center_id'          => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->whereNull('deleted_at')],
            'sales_representative_id' => ['nullable', 'integer', Rule::exists('sales_representatives', 'id')->whereNull('deleted_at')],

            // التحقق من أن القيمة الممررة بعد الترجمة هي كلاس صريح ومعتمد للحسابات المساعدة
            'sub_ledger_type' => [
                'required',
                'string',
                Rule::in([
                    \App\Models\Customer::class,
                    \App\Models\Supplier::class,
                    \App\Models\Treasury::class,
                    \App\Models\Bank::class,
                    \App\Models\Expense::class,
                    \App\Models\User::class,
                    \App\Models\SalesRepresentative::class,
                    \App\Models\Employee::class,
                ])
            ],
            'sub_ledger_id'   => ['required', 'integer'],

            'payment_method'  => ['required', Rule::in(['cash', 'bank'])],
            'fund_account_id' => ['required', 'exists:accounts,id'],

            // التحقق الشرطي المحمي للخزنة التحليلية
            'treasury_id'     => [
                'nullable',
                Rule::requiredIf(fn () => $this->input('payment_method') === 'cash'),
                'exists:treasuries,id'
            ],

            // التحقق الشرطي المحمي للبنك التحليلي
            'bank_id'         => [
                'nullable',
                Rule::requiredIf(fn () => $this->input('payment_method') === 'bank'),
                'exists:banks,id'
            ],

            'amount'                   => ['required', 'numeric', 'gt:0'],
            'voucher_date'             => ['required', 'date'],
            'notes'                    => ['nullable', 'string', 'max:1000'],
            'auto_settle_installments' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $accountId = $this->input('account_id');
                $costCenterId = $this->input('cost_center_id');

                $user = $this->user();
                if (empty($costCenterId)) {
                    $account = $accountId ? Account::find($accountId) : null;
                    if ($user && $user->scopedCostCenterId()) {
                        $validator->errors()->add(
                            'cost_center_id',
                            'مركز التكلفة المعيّن لحسابك غير مفعل أو غير صالح للربط المباشر.'
                        );
                    } elseif ($account && $account->requires_cost_center) {
                        $validator->errors()->add(
                            'cost_center_id',
                            "الحساب ({$account->name}) يتطلب تحديد مركز تكلفة."
                        );
                    } elseif (CostCenter::hasActiveLeafCenters()) {
                        $validator->errors()->add('cost_center_id', 'يجب تحديد مركز التكلفة.');
                    }
                }

                // السماح بالتحويل (سند صرف) نحو خزينة رئيسية أو بنك آخر، مع منع القبض/السحب منهما
                if ($user && $this->input('voucher_type') === 'receipt') {
                    $subLedgerType = $this->input('sub_ledger_type');
                    $subLedgerId = (int) $this->input('sub_ledger_id');

                    if (
                        $subLedgerType === \App\Models\Treasury::class
                        && $user->scopedTreasuryId()
                        && $subLedgerId !== $user->scopedTreasuryId()
                    ) {
                        $validator->errors()->add(
                            'sub_ledger_id',
                            'لا يمكنك إصدار سند قبض/سحب من خزينة أخرى. يُسمح لك بالتحويل (سند صرف) إليها فقط.'
                        );
                    }

                    if (
                        $subLedgerType === \App\Models\Bank::class
                        && $user->scopedBankId()
                        && $subLedgerId !== $user->scopedBankId()
                    ) {
                        $validator->errors()->add(
                            'sub_ledger_id',
                            'لا يمكنك إصدار سند قبض/سحب من حساب بنكي آخر. يُسمح لك بالتحويل (سند صرف) إليه فقط.'
                        );
                    }
                }

                if (!empty($costCenterId)) {
                    $costCenter = CostCenter::find($costCenterId);
                    if ($costCenter && !$costCenter->is_active) {
                        $validator->errors()->add('cost_center_id', 'مركز التكلفة المحدد غير مفعل حالياً.');
                    } elseif ($costCenter && $costCenter->hasChildren()) {
                        $validator->errors()->add('cost_center_id', 'لا يمكن الربط المباشر بمركز تكلفة رئيسي له فروع. يرجى اختيار مركز فرعي نهائي.');
                    }
                }

                if ($this->input('sub_ledger_type') === \App\Models\Employee::class) {
                    $employee = \App\Models\Employee::find($this->input('sub_ledger_id'));
                    if (!$employee) {
                        $validator->errors()->add('sub_ledger_id', 'الموظف المحدد غير موجود.');
                    } elseif (!$employee->is_active) {
                        $validator->errors()->add('sub_ledger_id', 'الموظف المحدد غير نشط حالياً.');
                    }
                }

                if ($this->filled('sales_representative_id') && Setting::get('sales_enable_representatives', false)) {
                    $currentVoucher = $this->route('voucher');
                    $incomingRepId = (int) $this->input('sales_representative_id');
                    if (!$currentVoucher || (int) $currentVoucher->sales_representative_id !== $incomingRepId) {
                        $rep = SalesRepresentative::find($incomingRepId);
                        if ($rep && !$rep->is_active) {
                            $validator->errors()->add('sales_representative_id', 'مندوب المبيعات المحدد غير مفعل حالياً.');
                        }
                    }
                }
            },
        ];
    }

    /**
     * تخصيص أسماء الحقول لتظهر الأخطاء واضحة للمستخدم باللغة العربية
     */
    public function attributes(): array
    {
        return [
            'voucher_type'             => 'نوع السند المالي',
            'status'                   => 'حالة السند المالي',
            'account_id'               => 'الحساب المستهدف الرئيسي',
            'cost_center_id'           => 'مركز التكلفة',
            'sales_representative_id'  => 'مندوب المبيعات',
            'sub_ledger_type'          => 'نوع الحساب المساعد',
            'sub_ledger_id'            => 'الجهة أو الحساب المساعد الفرعي',
            'payment_method'           => 'طريقة الدفع',
            'fund_account_id'          => 'حساب الصندوق أو البنك التجميعي',
            'treasury_id'              => 'الخزنة الفرعية التحليلية',
            'bank_id'                  => 'الحساب البنكي الفرعي التحليلي',
            'amount'                   => 'المبلغ المالي',
            'voucher_date'             => 'تاريخ السند',
            'notes'                    => 'البيان والشرح',
            'auto_settle_installments' => 'تسوية الأقساط المستحقة تلقائياً',
        ];
    }
}