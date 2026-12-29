<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * بيانات الموظف كما يراها هو في شاشة «حسابي».
 * قائمة سماح صريحة: أي حقل إداري (مثل الملاحظات) أو حقل يُضاف مستقبلاً إلى EmployeeResource لا يظهر للموظف تلقائياً.
 */
class MyAccountEmployeeResource extends EmployeeResource
{
    private const VISIBLE_FIELDS = [
        'name',
        'job_title',
        'is_active',
        'basic_salary',
        'current_balance',
        'cost_center',
        'salary_period',
        'salary_due',
        'pending_purchases',
        'expected_balance',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return Arr::only(parent::toArray($request), self::VISIBLE_FIELDS);
    }
}
