<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\StoreCustomerRequest;
use App\Http\Requests\Customer\UpdateCustomerRequest;
use App\Http\Resources\Api\CustomerResource;
use App\Models\Customer;
use App\Models\Account;
use App\Services\SubLedgerOpeningBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerController extends Controller
{
    protected SubLedgerOpeningBalanceService $openingBalanceService;

    public function __construct(SubLedgerOpeningBalanceService $openingBalanceService)
    {
        $this->openingBalanceService = $openingBalanceService;

        // تطبيق حماية الصلاحيات التلقائية عبر الـ Policy المرتبط بالموديل
        $this->authorizeResource(Customer::class, 'customer');
    }

    /**
     * عرض قائمة العملاء مع حساب الأرصدة الفعلية برمجياً وتحميل فئة الأسعار
     */
    public function index(Request $request): JsonResponse
    {
        // تم تضمين 'priceList' و 'salesRepresentative' في الـ Eager Loading لشحن البيانات فوراً للفرونت إند
        $customers = Customer::with(['account', 'priceList', 'salesRepresentative'])
                             ->when($request->filled('sales_representative_id'), function ($query) use ($request) {
                                 $query->where('sales_representative_id', $request->input('sales_representative_id'));
                             })
                             ->withSum('journalLines', 'debit')
                             ->withSum('journalLines', 'credit')
                             ->latest()
                             ->get();

        return response()->json([
            'success' => true,
            'data'    => CustomerResource::collection($customers)
        ]);
    }

    /**
     * إنشاء عميل جديد ومزامنة قيد الرصيد الافتتاحي الصامت بالتزامن داخل الـ Transaction
     */
    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $validatedData = $request->validated();

        return DB::transaction(function () use ($validatedData) {
            // جلب حساب العملاء الإجمالي الثابت من شجرة الحسابات
            $parentAccount = Account::where('code', Account::CODE_CUSTOMERS)->firstOrFail();

            // 1. إنشاء سجل العميل أولاً وحقن معرف فئة الأسعار المحددة له للتأسيس
            $customer = Customer::create([
                'name'            => $validatedData['name'],
                'phone'           => $validatedData['phone'] ?? null,
                'email'           => $validatedData['email'] ?? null,
                'credit_limit'    => $validatedData['credit_limit'] ?? 0.00,
                'account_id'      => $parentAccount->id,
                'opening_balance'         => 0.00,
                'current_balance'         => 0.00,
                'price_list_id'           => $validatedData['price_list_id'] ?? null,
                'sales_representative_id' => $validatedData['sales_representative_id'] ?? null,
            ]);

            // 2. استدعاء السرفيس لتوليد القيد الموازن وتحديث أرصدة الشجرة والعميل
            if (isset($validatedData['opening_balance']) && round((float)$validatedData['opening_balance'], 2) != 0.0) {
                $this->openingBalanceService->syncOpeningBalance($customer, (float)$validatedData['opening_balance']);
            }

            // تحميل علاقة فئة السعر والمندوب بعد تحديث الأرصدة الفعلية
            $customer->refresh()->load(['account', 'priceList', 'salesRepresentative']);

            return response()->json([
                'success' => true,
                'message' => 'تم إنشاء سجل العميل ومزامنة رصيده الافتتاحي بنجاح.',
                'data'    => new CustomerResource($customer)
            ], 201);
        });
    }

    /**
     * عرض تفاصيل عميل محدد
     */
    public function show(Customer $customer): JsonResponse
    {
        // تحميل علاقة فئة السعر والمندوب للعميل المستهدف
        $customer->load(['account', 'priceList', 'salesRepresentative'])
                 ->loadSum('journalLines', 'debit')
                 ->loadSum('journalLines', 'credit');

        return response()->json([
            'success' => true,
            'data'    => new CustomerResource($customer)
        ]);
    }

    /**
     * تحديث بيانات العميل وإعادة صياغة قيد الرصيد الافتتاحي تلقائياً عند التعديل
     */
    public function update(UpdateCustomerRequest $request, Customer $customer): JsonResponse
    {
        $validatedData = $request->validated();

        return DB::transaction(function () use ($validatedData, $customer) {
            // 1. تحديث البيانات مع فحص وجود المفاتيح للسماح بتفريغ القيم أو تعيينها كـ null (مثل فئة السعر الافتراضية)
            $customer->update([
                'name'          => $validatedData['name'],
                'phone'         => array_key_exists('phone', $validatedData) ? $validatedData['phone'] : $customer->phone,
                'email'         => array_key_exists('email', $validatedData) ? $validatedData['email'] : $customer->email,
                'credit_limit'            => array_key_exists('credit_limit', $validatedData) ? ($validatedData['credit_limit'] ?? 0.00) : $customer->credit_limit,
                'price_list_id'           => array_key_exists('price_list_id', $validatedData) ? $validatedData['price_list_id'] : $customer->price_list_id,
                'sales_representative_id' => array_key_exists('sales_representative_id', $validatedData) ? $validatedData['sales_representative_id'] : $customer->sales_representative_id,
            ]);

            // 2. مزامنة الرصيد الافتتاحي المضمن (استراتيجية مسح الأثر المحاسبي القديم وإعادة البناء)
            if (array_key_exists('opening_balance', $validatedData)) {
                $this->openingBalanceService->syncOpeningBalance($customer, (float) ($validatedData['opening_balance'] ?? 0));
            }

            // إعادة تحميل الكائن بالروابط وفئة الأسعار والمندوب لوزن مصفوفة الـ JSON المرسلة
            $customer->refresh()->load(['account', 'priceList', 'salesRepresentative'])
                     ->loadSum('journalLines', 'debit')
                     ->loadSum('journalLines', 'credit');

            return response()->json([
                'success' => true,
                'message' => 'تم تحديث بيانات العميل بنجاح وإعادة احتساب الرصيد الافتتاحي.',
                'data'    => new CustomerResource($customer)
            ]);
        });
    }

    /**
     * حذف سجل العميل ناعماً وعكس أثره المالي الافتتاحي بالكامل من الدفاتر الماليّة قبل الحذف
     */
    public function destroy(Customer $customer): JsonResponse
    {
        // منع حذف عميل مخصص لمشتريات موظف حتى لا ينفصل الموظف عن حساب مشترياته
        if ($customer->employee()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن حذف هذا العميل لأنه مرتبط بمشتريات الموظف (' . $customer->employee()->value('name') . '). افصل الربط من شاشة الموظفين أولاً.',
            ], 422);
        }

        return DB::transaction(function () use ($customer) {
            // عكس وتصفير الأثر المالي للقيد الصامت المرتبط بالعميل من النظام قبل حذف السجل
            $this->openingBalanceService->syncOpeningBalance($customer, 0.00);

            $customer->delete();

            return response()->json([
                'success' => true,
                'message' => 'تم حذف سجل العميل وعكس أثره المالي من النظام تماماً.'
            ]);
        });
    }
}