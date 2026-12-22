<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\StoreEmployeeRequest;
use App\Http\Requests\Employee\UpdateEmployeeRequest;
use App\Http\Resources\Api\EmployeeResource;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Services\PayrollService;
use App\Services\SubLedgerOpeningBalanceService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class EmployeeController extends Controller
{
    public function __construct(
        protected SubLedgerOpeningBalanceService $openingBalanceService,
        protected PayrollService $payrollService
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

        $fromDate = !empty($validated['from_date']) ? Carbon::parse($validated['from_date'])->toDateString() : null;
        $toDate = !empty($validated['to_date']) ? Carbon::parse($validated['to_date'])->toDateString() : null;

        $baseQuery = fn () => JournalEntryLine::query()
            ->where('sub_ledger_type', Employee::class)
            ->where('sub_ledger_id', $employee->id)
            ->whereHas('journalEntry');

        // الرصيد السابق لبداية الفترة
        $previousBalance = 0.0;
        if ($fromDate) {
            $previous = $baseQuery()
                ->whereHas('journalEntry', fn ($q) => $q->whereDate('entry_date', '<', $fromDate))
                ->selectRaw('COALESCE(SUM(credit), 0) as total_credit, COALESCE(SUM(debit), 0) as total_debit')
                ->first();

            $previousBalance = round((float) $previous->total_credit - (float) $previous->total_debit, 2);
        }

        $lines = $baseQuery()
            ->with(['journalEntry.voucher', 'journalEntry.payrollRun'])
            ->whereHas('journalEntry', function ($q) use ($fromDate, $toDate) {
                if ($fromDate) {
                    $q->whereDate('entry_date', '>=', $fromDate);
                }
                if ($toDate) {
                    $q->whereDate('entry_date', '<=', $toDate);
                }
            })
            ->get()
            ->sortBy(fn (JournalEntryLine $line) => $line->journalEntry->entry_date->format('Y-m-d') . '-' . str_pad((string) $line->id, 12, '0', STR_PAD_LEFT))
            ->values();

        $running = $previousBalance;
        $totalCredit = 0.0;
        $totalDebit = 0.0;

        $rows = $lines->map(function (JournalEntryLine $line) use (&$running, &$totalCredit, &$totalDebit) {
            $entry = $line->journalEntry;
            $debit = round((float) $line->debit, 2);
            $credit = round((float) $line->credit, 2);

            $running = round($running + $credit - $debit, 2);
            $totalCredit += $credit;
            $totalDebit += $debit;

            [$kind, $description, $documentNumber] = $this->describeLine($line, $entry);

            return [
                'id'              => $line->id,
                'date'            => $entry->entry_date->format('Y-m-d'),
                'kind'            => $kind,
                'description'     => $description,
                'document_number' => $documentNumber,
                'voucher_id'      => $entry->voucher?->id,
                'debit'           => $debit,
                'credit'          => $credit,
                'balance'         => $running,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data'    => [
                'employee' => new EmployeeResource($employee->load(['costCenter', 'customer'])),
                'summary'  => [
                    'from_date'        => $fromDate,
                    'to_date'          => $toDate,
                    'previous_balance' => $previousBalance,
                    'total_credit'     => round($totalCredit, 2),
                    'total_debit'      => round($totalDebit, 2),
                    'closing_balance'  => $running,
                    'current_balance'  => round((float) $employee->current_balance, 2),
                ],
                'lines'    => $rows,
                // مشتريات الموظف بانتظار الخصم من الراتب (للعرض فقط، لا تدخل في رصيد الكشف أعلاه)
                'pending_purchases' => $this->payrollService->pendingPurchases($employee),
            ],
        ]);
    }

    /**
     * اشتقاق نوع الحركة وبيانها ورقم مستندها من مصدرها (رصيد افتتاحي، ترحيل راتب، سند، قيد)
     *
     * @return array{0: string, 1: string, 2: ?string}
     */
    private function describeLine(JournalEntryLine $line, JournalEntry $entry): array
    {
        if ($entry->type === JournalEntry::TYPE_OPENING_BALANCE) {
            return ['opening', 'رصيد افتتاحي', null];
        }

        if ($entry->payrollRun) {
            // السطر المدين داخل قيد الترحيل هو خصم مشتريات الموظف من راتبه
            if ((float) $line->debit > 0) {
                return ['purchases', 'خصم مشتريات من راتب شهر ' . $entry->payrollRun->period_label, $entry->entry_number];
            }

            return ['salary', 'راتب شهر ' . $entry->payrollRun->period_label, $entry->entry_number];
        }

        if ($entry->voucher) {
            $voucher = $entry->voucher;
            $isPayment = $voucher->voucher_type === 'payment';
            $fallback = $isPayment ? 'صرف' : 'استرداد';

            return [
                $isPayment ? 'payment' : 'receipt',
                !empty($voucher->notes) ? $voucher->notes : $fallback,
                $voucher->voucher_number,
            ];
        }

        return ['journal', $line->line_notes ?: ($entry->notes ?: 'قيد يومية'), $entry->entry_number];
    }
}
