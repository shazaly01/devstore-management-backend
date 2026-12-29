<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\EmployeePurchaseInvoiceResource;
use App\Http\Resources\Api\MyAccountEmployeeResource;
use App\Services\EmployeeStatementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * شاشة «حسابي»: كل موظف يرى حسابه فقط.
 * الموظف يُستنتج من المستخدم المسجّل ولا يُقبل معرّفه من المدخلات إطلاقاً.
 */
class MyAccountController extends Controller
{
    public function __construct(
        protected EmployeeStatementService $statementService
    ) {
    }

    /**
     * كشف حساب الموظف المرتبط بالمستخدم الحالي (للعرض فقط).
     */
    public function statement(Request $request): JsonResponse
    {
        // SoftDeletes تستبعد الموظف المحذوف تلقائياً
        $employee = $request->user()->employee;

        if (!$employee) {
            return $this->notLinkedResponse();
        }

        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date'   => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $statement = $this->statementService->build(
            $employee,
            $validated['from_date'] ?? null,
            $validated['to_date'] ?? null
        );

        return response()->json([
            'success' => true,
            'data'    => [
                'employee' => new MyAccountEmployeeResource($employee->load(['costCenter', 'customer'])),
                ...$statement,
            ],
        ]);
    }

    /**
     * أصناف فاتورة من مشتريات الموظف نفسه (للعرض فقط، ودون الحاجة لصلاحية المبيعات).
     */
    public function purchaseInvoice(Request $request, int $sale): JsonResponse
    {
        $employee = $request->user()->employee;

        if (!$employee) {
            return $this->notLinkedResponse();
        }

        return response()->json([
            'success' => true,
            'data'    => new EmployeePurchaseInvoiceResource($this->statementService->purchaseInvoice($employee, $sale)),
        ]);
    }

    private function notLinkedResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code'    => 'employee_not_linked',
            'message' => 'حسابك غير مرتبط بملف موظف. تواصل مع مدير النظام لربط حسابك.',
        ], 403);
    }
}
