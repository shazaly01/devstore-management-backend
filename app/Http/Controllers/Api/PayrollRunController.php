<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\PayPayrollRequest;
use App\Http\Requests\Payroll\StorePayrollRunRequest;
use App\Http\Resources\Api\PayrollRunResource;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Services\PayrollService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PayrollRunController extends Controller
{
    public function __construct(protected PayrollService $payrollService)
    {
    }

    /**
     * سجل ترحيلات الرواتب السابقة (الأحدث أولاً)
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('payroll', Employee::class);

        $perPage = max(1, min(100, (int) $request->input('per_page', 12)));

        $runs = PayrollRun::query()
            ->with(['journalEntry:id,entry_number', 'user:id,full_name'])
            ->withCount('lines')
            ->orderByDesc('period')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'data'    => PayrollRunResource::collection($runs->items()),
            'meta'    => [
                'current_page' => $runs->currentPage(),
                'last_page'    => $runs->lastPage(),
                'per_page'     => $runs->perPage(),
                'total'        => $runs->total(),
            ],
        ]);
    }

    /**
     * معاينة ترحيل شهر قبل التأكيد
     */
    public function preview(Request $request): JsonResponse
    {
        $this->authorize('payroll', Employee::class);

        $validated = $request->validate([
            'period'   => ['required', 'date_format:Y-m'],
            // تاريخ الترحيل المتوقع لاحتساب مشتريات الموظفين حتى هذا التاريخ (اختياري: آخر يوم في الشهر)
            'run_date' => ['nullable', 'date'],
        ]);

        return response()->json([
            'success' => true,
            'data'    => $this->payrollService->preview($validated['period'], $validated['run_date'] ?? null),
        ]);
    }

    /**
     * ترحيل رواتب الشهر
     */
    public function store(StorePayrollRunRequest $request): JsonResponse
    {
        $run = $this->payrollService->run($request->validated(), $request->user()->id);

        $totalDeduction = round((float) $run->lines->sum('purchases_deduction'), 2);
        $message = 'تم ترحيل رواتب شهر ' . $run->period_label . ' بنجاح.';

        if ($totalDeduction > 0) {
            $message .= ' وتم خصم مشتريات الموظفين بإجمالي ' . number_format($totalDeduction, 2) . '.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data'    => new PayrollRunResource($run),
        ], 201);
    }

    /**
     * تفاصيل ترحيل محدد مع أسطره
     */
    public function show(PayrollRun $payrollRun): JsonResponse
    {
        $this->authorize('payroll', Employee::class);

        return response()->json([
            'success' => true,
            'data'    => new PayrollRunResource($payrollRun->load(['lines.employee', 'lines.costCenter', 'journalEntry', 'user'])),
        ]);
    }

    /**
     * إلغاء ترحيل شهر وعكس قيده
     */
    public function destroy(PayrollRun $payrollRun): JsonResponse
    {
        $this->authorize('payroll', Employee::class);

        $label = $payrollRun->period_label;
        $this->payrollService->cancel($payrollRun);

        return response()->json([
            'success' => true,
            'message' => "تم إلغاء ترحيل رواتب شهر {$label} وعكس قيده بنجاح.",
        ]);
    }

    /**
     * صرف جماعي للرواتب (سند صرف مؤكد لكل موظف)
     */
    public function pay(PayPayrollRequest $request): JsonResponse
    {
        $vouchers = $this->payrollService->bulkPay($request->validated(), $request->user());

        return response()->json([
            'success' => true,
            'message' => 'تم صرف الرواتب بنجاح (' . $vouchers->count() . ' سند صرف).',
            'data'    => [
                'vouchers_count' => $vouchers->count(),
                'total_amount'   => round((float) $vouchers->sum('amount'), 2),
                'vouchers'       => $vouchers->map(fn ($v) => [
                    'id'             => $v->id,
                    'voucher_number' => $v->voucher_number,
                    'employee_id'    => $v->sub_ledger_id,
                    'amount'         => round((float) $v->amount, 2),
                ])->values(),
            ],
        ], 201);
    }
}
