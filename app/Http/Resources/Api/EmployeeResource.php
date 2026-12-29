<?php

namespace App\Http\Resources\Api;

use App\Models\PayrollRun;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeResource extends JsonResource
{
    /**
     * تحويل كائن الموظف إلى مصفوفة قابلة للعرض عبر API.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $currentBalance = round((float) $this->current_balance, 2);
        $openingBalance = round((float) $this->opening_balance, 2);
        $salaryPeriod = now()->format('Y-m');
        $salaryDue = $this->is_active && !$this->isPeriodPosted($request, $salaryPeriod)
            ? round((float) $this->basic_salary, 2)
            : 0.00;

        return [
            'id'              => $this->id,
            'account_id'      => $this->account_id,
            'name'            => $this->name,
            'phone'           => $this->phone,
            'email'           => $this->email,
            'national_id'     => $this->national_id,
            'job_title'       => $this->job_title,
            'basic_salary'    => (float) $this->basic_salary,
            'hire_date'       => $this->hire_date ? $this->hire_date->format('Y-m-d') : null,
            'is_active'       => (bool) $this->is_active,
            'notes'           => $this->notes,

            // الرصيد: موجب = له (مستحق للموظف)، سالب = عليه (سلف غير مستردة)
            'opening_balance'      => $openingBalance,
            'opening_balance_side' => $openingBalance < 0 ? 'debit' : 'credit',
            'current_balance'      => $currentBalance,
            'balance_status'       => $currentBalance > 0 ? 'credit' : ($currentBalance < 0 ? 'debit' : 'settled'),

            'cost_center_id'  => $this->cost_center_id,
            'cost_center'     => $this->whenLoaded('costCenter', function () {
                return $this->costCenter ? [
                    'id'   => $this->costCenter->id,
                    'code' => $this->costCenter->code,
                    'name' => $this->costCenter->name,
                ] : null;
            }),
            // العميل المرتبط لمشتريات الموظف الشخصية؛ رصيده الموجب = مشتريات لم تُخصم بعد من الراتب
            'customer_id'     => $this->customer_id,
            'customer'        => $this->whenLoaded('customer', function () {
                return $this->customer ? [
                    'id'              => $this->customer->id,
                    'name'            => $this->customer->name,
                    'price_list_id'   => $this->customer->price_list_id,
                    'current_balance' => round((float) $this->customer->current_balance, 2),
                ] : null;
            }),
            // راتب الشهر الحالي الذي لم يُرحَّل بعد (صفر إذا رُحّل الشهر لأنه أصبح ضمن الرصيد)
            'salary_period'     => $salaryPeriod,
            'salary_due'        => $salaryDue,
            // مشتريات بانتظار الخصم والصافي المتوقع للموظف بعد إضافة راتبه وخصمها في الترحيل القادم
            // (relationLoaded وليس whenLoaded: الأخيرة تعيد null للموظف الذي لا عميل مرتبطاً به فيظهر صافيه صفراً)
            'pending_purchases' => $this->when($this->resource->relationLoaded('customer'), fn () => $this->pendingPurchasesAmount()),
            'expected_balance'  => $this->when($this->resource->relationLoaded('customer'), fn () => $this->netAfterPayroll($salaryDue, $this->pendingPurchasesAmount())),
            'account'         => $this->whenLoaded('account', function () {
                return [
                    'id'              => $this->account->id,
                    'code'            => $this->account->code,
                    'name'            => $this->account->name,
                    'type'            => $this->account->type,
                    'nature'          => $this->account->nature,
                    'current_balance' => (float) $this->account->current_balance,
                ];
            }),
            'created_at'      => $this->created_at ? $this->created_at->toISOString() : null,
            'updated_at'      => $this->updated_at ? $this->updated_at->toISOString() : null,
        ];
    }

    /**
     * هل رُحّلت رواتب الشهر؟ تُحفظ النتيجة على الطلب حتى لا يتكرر الاستعلام لكل موظف في القائمة
     */
    protected function isPeriodPosted(Request $request, string $period): bool
    {
        $key = "payroll_period_posted_{$period}";

        if (!$request->attributes->has($key)) {
            $request->attributes->set($key, PayrollRun::where('period', $period)->exists());
        }

        return $request->attributes->get($key);
    }

    /**
     * الرصيد المدين للعميل المرتبط (صفر إن لم يوجد عميل أو كان رصيده دائناً)
     */
    protected function pendingPurchasesAmount(): float
    {
        return $this->customer ? round(max(0.0, (float) $this->customer->current_balance), 2) : 0.00;
    }
}
