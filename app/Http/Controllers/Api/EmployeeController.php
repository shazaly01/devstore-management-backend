<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\StoreEmployeeRequest;
use App\Http\Requests\Employee\UpdateEmployeeRequest;
use App\Http\Resources\Api\EmployeePurchaseInvoiceResource;
use App\Http\Resources\Api\EmployeeResource;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Services\EmployeeStatementService;
use App\Services\SubLedgerOpeningBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class EmployeeController extends Controller
{
    public function __construct(
        protected SubLedgerOpeningBalanceService $openingBalanceService,
        protected EmployeeStatementService $statementService
    ) {
    }

    /**
     * عرض قائمة الموظفين مع الفلترة والبحث والترقيم.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', Employee::class);

        $query = Employee::query()->with(['account', 'costCenter', 'customer']);

        // الفلترة حسب البحث (الاسم، الهاتف، الرقم الوطني، المسمى الوظيفي)
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('national_id', 'like', "%{$search}%")
                  ->orWhere('job_title', 'like', "%{$search}%");
            });
        }

        if ($request->boolean('active_only')) {
            $query->active();
        }

        // الفلترة حسب الحالة (نشط / غير نشط)
        if ($request->has('is_active') && $request->input('is_active') !== null && $request->input('is_active') !== '') {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $perPage = max(1, min(1000, (int) $request->input('per_page', 15)));
        $employees = $query->orderBy('name')->orderBy('id')->paginate($perPage);

        return EmployeeResource::collection($employees);
    }

    /**
     * إنشاء موظف جديد وربطه بالحساب التجميعي للموظفين (2104) ومزامنة رصيده الافتتاحي إن وجد.
     */
    public function store(StoreEmployeeRequest $request): JsonResponse
    {
        $data = $request->validated();
        $openingBalance = $request->signedOpeningBalance();

        $employee = DB::transaction(function () use ($data, $openingBalance) {
            $payrollAccount = Account::where('code', Account::CODE_EMPLOYEE_PAYROLL)->firstOrFail();

            $employee = Employee::create([
                'name'            => trim((string) $data['name']),
                'phone'           => $data['phone'] ?? null,
                'email'           => $data['email'] ?? null,
                'national_id'     => $data['national_id'] ?? null,
                'job_title'       => $data['job_title'] ?? null,
                'basic_salary'    => $data['basic_salary'] ?? 0.00,
                'hire_date'       => $data['hire_date'] ?? null,
                'account_id'      => $payrollAccount->id,
                'cost_center_id'  => $data['cost_center_id'] ?? null,
                'opening_balance' => 0.00,
                'current_balance' => 0.00,
                'is_active'       => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                'notes'           => $data['notes'] ?? null,
            ]);

            if ($openingBalance !== null && $openingBalance != 0.0) {
                $this->openingBalanceService->syncOpeningBalance($employee, $openingBalance);
            }

            $this->syncPurchasesCustomer($employee, $data);

            return $employee;
        });

        return (new EmployeeResource($employee->refresh()->load(['account', 'costCenter', 'customer'])))
            ->additional(['message' => 'تم إضافة الموظف بنجاح.'])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * عرض تفاصيل موظف محدد.
     */
    public function show(Employee $employee): EmployeeResource
    {
        $this->authorize('view', $employee);

        return new EmployeeResource($employee->load(['account', 'costCenter', 'customer']));
    }

    /**
     * تحديث بيانات الموظف ومزامنة رصيده الافتتاحي عند تعديله.
     */
    public function update(UpdateEmployeeRequest $request, Employee $employee): EmployeeResource
    {
        $data = $request->validated();
        $openingBalance = $request->signedOpeningBalance();

        DB::transaction(function () use ($data, $openingBalance, $employee) {
            $payload = [];

            foreach (['name', 'phone', 'email', 'national_id', 'job_title', 'basic_salary', 'hire_date', 'cost_center_id', 'notes'] as $field) {
                if (array_key_exists($field, $data)) {
                    $payload[$field] = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                }
            }

            if (array_key_exists('basic_salary', $payload) && $payload['basic_salary'] === null) {
                $payload['basic_salary'] = 0.00;
            }

            if (array_key_exists('is_active', $data)) {
                $payload['is_active'] = (bool) $data['is_active'];
            }

            if (!empty($payload)) {
                $employee->update($payload);
            }

            if ($openingBalance !== null) {
                $this->openingBalanceService->syncOpeningBalance($employee, $openingBalance);
            }

            $this->syncPurchasesCustomer($employee, $data);
        });

        return new EmployeeResource($employee->refresh()->load(['account', 'costCenter', 'customer']));
    }

    /**
     * ضبط العميل المرتبط بمشتريات الموظف:
     * - customer_id مُرسل بقيمة: ربط العميل المختار.
     * - create_customer = true ولا يوجد ربط: إنشاء عميل باسم «الموظف (موظف)» بقائمة الأسعار المختارة.
     * - customer_id مُرسل فارغاً بدون create_customer: فك الربط.
     * - لا شيء مُرسل: يبقى الربط كما هو.
     */
    protected function syncPurchasesCustomer(Employee $employee, array $data): void
    {
        if (!empty($data['customer_id'])) {
            $employee->update(['customer_id' => (int) $data['customer_id']]);

            return;
        }

        if (!empty($data['create_customer'])) {
            if ($employee->customer_id) {
                return;
            }

            $customer = Customer::create([
                'name'            => trim((string) $employee->name) . ' (موظف)',
                'phone'           => $employee->phone,
                'email'           => null,
                'credit_limit'    => 0.00,
                'account_id'      => Account::where('code', Account::CODE_CUSTOMERS)->value('id'),
                'opening_balance' => 0.00,
                'current_balance' => 0.00,
                'price_list_id'   => $data['customer_price_list_id'] ?? null,
            ]);

            $employee->update(['customer_id' => $customer->id]);

            return;
        }

        if (array_key_exists('customer_id', $data)) {
            $employee->update(['customer_id' => null]);
        }
    }

    /**
     * حذف موظف (Soft Delete) مع منع الحذف إذا كانت له حركات أو سندات أو رواتب مرحّلة.
     */
    public function destroy(Employee $employee): JsonResponse
    {
        $this->authorize('delete', $employee);

        $hasOperationalLines = $employee->journalLines()
            ->whereHas('journalEntry', fn ($q) => $q->where('type', '!=', JournalEntry::TYPE_OPENING_BALANCE))
            ->exists();

        if ($hasOperationalLines || $employee->vouchers()->exists() || $employee->payrollLines()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن حذف الموظف لوجود رواتب أو سندات أو حركات مالية مرتبطة به؛ يمكنك تعطيله بدلاً من الحذف.',
            ], 422);
        }

        DB::transaction(function () use ($employee) {
            $this->openingBalanceService->syncOpeningBalance($employee, 0.00);
            // الحذف الناعم لا يُشغّل nullOnDelete، فيُفك ربط المستخدم هنا حتى لا يبقى مشيراً لموظف محذوف
            $employee->users()->withTrashed()->update(['employee_id' => null]);
            $employee->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'تم حذف الموظف بنجاح.',
        ]);
    }

    /**
     * كشف حساب الموظف: الرصيد السابق، الحركات بالرصيد التراكمي، والملخص.
     * الرصيد الموجب = له (مستحق للموظف)، السالب = عليه (سلف).
     */
    public function statement(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('view', $employee);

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
                'employee' => new EmployeeResource($employee->load(['costCenter', 'customer'])),
                ...$statement,
            ],
        ]);
    }

    /**
     * أصناف فاتورة من مشتريات الموظف (نافذة الفاتورة في كشف الحساب).
     */
    public function purchaseInvoice(Employee $employee, int $sale): JsonResponse
    {
        $this->authorize('view', $employee);

        return response()->json([
            'success' => true,
            'data'    => new EmployeePurchaseInvoiceResource($this->statementService->purchaseInvoice($employee, $sale)),
        ]);
    }
}
