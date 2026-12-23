<?php

namespace App\Http\Controllers\Api\RepPortal;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureActiveSalesRepresentative;
use App\Http\Resources\Api\RepPortal\RepCustomerResource;
use App\Http\Resources\Api\RepPortal\RepSaleResource;
use App\Http\Resources\Api\RepPortal\RepVoucherResource;
use App\Models\Customer;
use App\Services\RepPortal\RepPortalService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * عملاء المندوب على الجوال: القائمة، بطاقة العميل، وكشف حسابه
 */
class RepCustomerController extends Controller
{
    public function __construct(protected RepPortalService $repPortalService)
    {
    }

    /**
     * قائمة عملاء المندوب المسندين إليه فقط
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'search'       => ['nullable', 'string', 'max:100'],
            'only_debtors' => ['nullable', 'boolean'],
            'only_overdue' => ['nullable', 'boolean'],
            'per_page'     => ['nullable', 'integer', 'min:5', 'max:50'],
        ]);

        $rep = $request->attributes->get(EnsureActiveSalesRepresentative::ATTRIBUTE);

        return RepCustomerResource::collection(
            $this->repPortalService->paginateCustomers($rep, [
                'search'       => $validated['search'] ?? null,
                'only_debtors' => $request->boolean('only_debtors'),
                'only_overdue' => $request->boolean('only_overdue'),
                'per_page'     => $validated['per_page'] ?? 20,
            ])
        );
    }

    /**
     * بطاقة العميل: رصيده وفواتيره المفتوحة بأقساطها وآخر فواتيره وسداداته
     */
    public function show(Customer $customer): JsonResponse
    {
        $this->authorize('viewAsRepresentative', $customer);

        $details = $this->repPortalService->customerDetails($customer);

        return response()->json([
            'success' => true,
            'data'    => [
                'customer'             => new RepCustomerResource($details['customer']),
                'installments_enabled' => $this->repPortalService->installmentsEnabled(),
                'open_invoices'        => RepSaleResource::collection($details['open_invoices']),
                'recent_sales'         => RepSaleResource::collection($details['recent_sales']),
                'recent_receipts'      => RepVoucherResource::collection($details['recent_receipts']),
            ],
        ]);
    }

    /**
     * كشف حساب العميل المبسّط بالرصيد التراكمي
     */
    public function statement(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('viewAsRepresentative', $customer);

        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date'   => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $fromDate = !empty($validated['from_date']) ? Carbon::parse($validated['from_date'])->startOfDay() : null;
        $toDate = !empty($validated['to_date']) ? Carbon::parse($validated['to_date'])->endOfDay() : null;

        return response()->json([
            'success' => true,
            'data'    => [
                'customer' => [
                    'id'   => (int) $customer->id,
                    'name' => (string) $customer->name,
                ],
                ...$this->repPortalService->customerStatement($customer, $fromDate, $toDate),
            ],
        ]);
    }
}
