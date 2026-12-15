<?php

namespace App\Http\Requests\JournalEntry;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Illuminate\Validation\Rule;
use App\Models\Account;
use App\Models\CostCenter;
use App\Models\JournalEntry;

class UpdateJournalEntryRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * اعتراض مصفوفة الأسطر وتطهيرها بتحويل النصوص المختصرة لكلاسات كاملة قبل الفحص عند التعديل
     */
    protected function prepareForValidation()
    {
        $typeMap = [
            'customer'             => \App\Models\Customer::class,
            'client'               => \App\Models\Customer::class,
            'supplier'             => \App\Models\Supplier::class,
            'treasury'             => \App\Models\Treasury::class,
            'bank'                 => \App\Models\Bank::class,
            'expense'              => \App\Models\Expense::class,
            'user'                 => \App\Models\User::class,
            'designer'             => \App\Models\User::class,
            'store'                => \App\Models\Store::class,
            'employee'             => \App\Models\Employee::class,
            'sales_representative' => \App\Models\SalesRepresentative::class,
            'salesrepresentative'  => \App\Models\SalesRepresentative::class,
            'sales_rep'            => \App\Models\SalesRepresentative::class,
            'representative'       => \App\Models\SalesRepresentative::class,
        ];

        if ($this->has('lines') && is_array($this->input('lines'))) {
            $lines = $this->input('lines');
            $user = $this->user();
            $defaultCostCenterId = ($user && !empty($user->cost_center_id))
                ? $user->resolveDefaultCostCenterId()
                : null;

            $lineAccountIds = $defaultCostCenterId
                ? array_values(array_unique(array_filter(array_column($lines, 'account_id'))))
                : [];
            $lineAccountsMap = !empty($lineAccountIds)
                ? Account::whereIn('id', $lineAccountIds)->get()->keyBy('id')
                : collect();

            foreach ($lines as $index => $line) {
                if (isset($line['sub_ledger_type'])) {
                    $shortType = strtolower(trim($line['sub_ledger_type']));
                    if (array_key_exists($shortType, $typeMap)) {
                        $lines[$index]['sub_ledger_type'] = $typeMap[$shortType];
                    }
                }

                // حقن مركز التكلفة الافتراضي لموظف الفرع تلقائياً على أسطر الإيرادات/المصروفات أو الحسابات الملزمة
                if ($defaultCostCenterId && empty($line['cost_center_id']) && !empty($line['account_id'])) {
                    $acc = $lineAccountsMap->get((int) $line['account_id']);
                    if ($acc && ($acc->requires_cost_center || in_array(substr((string) $acc->code, 0, 1), ['3', '4'], true))) {
                        $lines[$index]['cost_center_id'] = $defaultCostCenterId;
                    }
                }
            }
            $this->merge(['lines' => $lines]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        // جلب معرف القيد الحالي من المسار لتجاهله في فحص فريد رقم القيد
        $journalEntryId = $this->route('journal_entry')?->id ?? $this->route('journal_entry');

        return [
            'entry_number'            => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('journal_entries', 'entry_number')->ignore($journalEntryId)
            ],
            'entry_date'              => 'required|date',
            'type'                    => [
                'required',
                'string',
                'max:20',
                Rule::in([
                    JournalEntry::TYPE_JOURNAL,
                    JournalEntry::TYPE_RECEIPT,
                    JournalEntry::TYPE_PAYMENT,
                    JournalEntry::TYPE_OPENING_BALANCE,
                    JournalEntry::TYPE_ADJUSTMENT,
                ]),
            ],
            'notes'                   => 'nullable|string|max:1000',
            'lines'                   => 'required|array|min:2',
            'lines.*.account_id'      => 'required|integer|exists:accounts,id',
            'lines.*.cost_center_id'  => ['nullable', 'integer', Rule::exists('cost_centers', 'id')->whereNull('deleted_at')],
            'lines.*.debit'           => 'required|numeric|min:0',
            'lines.*.credit'          => 'required|numeric|min:0',
            'lines.*.line_notes'      => 'nullable|string|max:500',
            'lines.*.sub_ledger_type' => [
                'nullable',
                'string',
                Rule::in([
                    \App\Models\Customer::class,
                    \App\Models\Supplier::class,
                    \App\Models\Treasury::class,
                    \App\Models\Bank::class,
                    \App\Models\Expense::class,
                    \App\Models\User::class,
                    \App\Models\Store::class,
                    \App\Models\Employee::class,
                    \App\Models\SalesRepresentative::class,
                ])
            ],
            'lines.*.sub_ledger_id'   => 'nullable|integer',
        ];
    }

    /**
     * قواعد تحقق مخصصة ومتطورة للعمليات المالية والقيود المركبة عند التعديل
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $lines = $this->input('lines', []);
                $totalDebit = 0;
                $totalCredit = 0;

                // حماية الأداء: تجميع المعرفات وعمل استعلام موحد لمعرفة الحسابات الآباء ومراكز التكلفة
                $accountIds = array_filter(array_column($lines, 'account_id'));
                $accountsMap = !empty($accountIds)
                    ? Account::whereIn('id', $accountIds)->get()->keyBy('id')
                    : collect();
                $parentAccountIds = !empty($accountIds)
                    ? Account::whereIn('parent_id', $accountIds)->pluck('parent_id')->unique()->toArray()
                    : [];

                $costCenterIds = array_values(array_unique(array_filter(array_column($lines, 'cost_center_id'))));
                $costCentersMap = !empty($costCenterIds)
                    ? CostCenter::whereIn('id', $costCenterIds)->get()->keyBy('id')
                    : collect();
                $parentCostCenterIds = !empty($costCenterIds)
                    ? CostCenter::whereIn('parent_id', $costCenterIds)->pluck('parent_id')->unique()->toArray()
                    : [];

                $hasActiveLeafCenters = CostCenter::hasActiveLeafCenters();
                $userCostCenterId = $this->user()?->cost_center_id ? (int) $this->user()->cost_center_id : null;

                foreach ($lines as $index => $line) {
                    $accountId = isset($line['account_id']) ? (int)$line['account_id'] : null;
                    $costCenterId = !empty($line['cost_center_id']) ? (int)$line['cost_center_id'] : null;
                    $debit = isset($line['debit']) ? (float)$line['debit'] : 0.00;
                    $credit = isset($line['credit']) ? (float)$line['credit'] : 0.00;

                    // منع الحركة المادية على الحسابات الأب التجميعية
                    if ($accountId && in_array($accountId, $parentAccountIds)) {
                        $validator->errors()->add("lines.{$index}.account_id", "لا يمكن تسجيل حركات مالية مباشرة على حساب أب تجميعي. يرجى اختيار حساب فرعي نهائي.");
                    }

                    // منع موظف الفرع من تسجيل حركات على مركز تكلفة مختلف عن مركزه
                    if ($userCostCenterId && $costCenterId && $costCenterId !== $userCostCenterId) {
                        $validator->errors()->add("lines.{$index}.cost_center_id", "لا يمكنك تسجيل حركات على مركز تكلفة مختلف عن مركزك المحدد.");
                    }

                    // التحقق من إلزامية وصلاحية مركز التكلفة على السطر
                    $account = $accountId ? $accountsMap->get($accountId) : null;
                    $isPnlAccount = $account && in_array(substr((string) $account->code, 0, 1), ['3', '4'], true);

                    if ($account && !$costCenterId && ($account->requires_cost_center || ($hasActiveLeafCenters && $isPnlAccount))) {
                        $validator->errors()->add("lines.{$index}.cost_center_id", "الحساب ({$account->name}) يتطلب تحديد مركز تكلفة.");
                    }

                    if ($costCenterId) {
                        $costCenter = $costCentersMap->get($costCenterId);
                        if ($costCenter && !$costCenter->is_active) {
                            $validator->errors()->add("lines.{$index}.cost_center_id", "مركز التكلفة المحدد غير مفعل حالياً.");
                        } elseif (in_array($costCenterId, $parentCostCenterIds)) {
                            $validator->errors()->add("lines.{$index}.cost_center_id", "لا يمكن الربط المباشر بمركز تكلفة رئيسي له فروع. يرجى اختيار مركز فرعي نهائي.");
                        }
                    }

                    if ($debit == 0 && $credit == 0) {
                        $validator->errors()->add("lines.{$index}.debit", "يجب إدخال قيمة في خانة المدين أو الدائن، لا يمكن تركهما معاً بصفر.");
                    }

                    if ($debit > 0 && $credit > 0) {
                        $validator->errors()->add("lines.{$index}.credit", "لا يمكن إدخال قيمة في خانتي المدين والدائن معاً لنفس السطر.");
                    }

                    $totalDebit += $debit;
                    $totalCredit += $credit;
                }

                if (round($totalDebit, 2) !== round($totalCredit, 2)) {
                    $validator->errors()->add('journal_balance', "القيد غير متوازن محاسبياً! إجمالي المدين ({$totalDebit}) يجب أن يساوي إجمالي الدائن ({$totalCredit}). الفرق الحالي: " . abs($totalDebit - $totalCredit));
                }
            }
        ];
    }

    /**
     * تخصيص أسماء الحقول لعرض أخطاء واضحة للمستخدم
     */
    public function attributes(): array
    {
        return [
            'entry_number'       => 'رقم القيد',
            'entry_date'         => 'تاريخ القيد',
            'type'               => 'نوع القيد',
            'lines'              => 'أسطر القيد',
            'lines.*.account_id'     => 'الحساب المالي',
            'lines.*.cost_center_id' => 'مركز التكلفة',
            'lines.*.debit'          => 'مدين',
            'lines.*.credit'     => 'دائن',
        ];
    }
}
