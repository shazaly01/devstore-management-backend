<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SalesRepresentative\StoreSalesRepresentativeRequest;
use App\Http\Requests\SalesRepresentative\UpdateSalesRepresentativeRequest;
use App\Http\Resources\Api\SalesRepresentativeResource;
use App\Models\Account;
use App\Models\SalesRepresentative;
use App\Services\SubLedgerOpeningBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SalesRepresentativeController extends Controller
{
    protected SubLedgerOpeningBalanceService $openingBalanceService;

    public function __construct(SubLedgerOpeningBalanceService $openingBalanceService)
    {
        $this->openingBalanceService = $openingBalanceService;
        $this->authorizeResource(SalesRepresentative::class, 'sales_representative');
    }

    /**
     * عرض قائمة مناديب المبيعات مع الفلترة حسب البحث والمنطقة وحالة التفعيل
     */
    public function index(Request $request): JsonResponse
    {
        $query = SalesRepresentative::query()
            ->with('account')
            ->withCount('customers')
            ->when($request->boolean('active_only'), fn ($q) => $q->active())
            ->when(
                $request->has('is_active') && $request->input('is_active') !== null && $request->input('is_active') !== '',
                fn ($q) => $q->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN))
            )
            ->when($request->filled('territory'), function ($q) use ($request) {
                $territory = trim((string) $request->input('territory'));
                $q->where('territory', 'like', "%{$territory}%");
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = trim((string) $request->input('search'));
                $q->where(function ($sub) use ($search) {
                    $sub->where('code', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('territory', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->orderBy('id');

        if ($request->filled('per_page')) {
            $perPage = max(1, min(100, (int) $request->input('per_page', 15)));
            $paginated = $query->paginate($perPage);

            return response()->json([
                'success' => true,
                'data'    => SalesRepresentativeResource::collection($paginated->items()),
                'meta'    => [
                    'current_page' => $paginated->currentPage(),
                    'last_page'    => $paginated->lastPage(),
                    'per_page'     => $paginated->perPage(),
                    'total'        => $paginated->total(),
                ],
            ]);
        }

        $representatives = $query->get();

        return response()->json([
            'success' => true,
            'data'    => SalesRepresentativeResource::collection($representatives),
        ]);
    }

    /**
     * إنشاء مندوب مبيعات جديد وربطه بالحساب التجميعي (2105) ومزامنة الرصيد الافتتاحي إن وُجد
     */
    public function store(StoreSalesRepresentativeRequest $request): JsonResponse
    {
        $validatedData = $request->validated();

        return DB::transaction(function () use ($validatedData) {
            $parentAccount = Account::where('code', Account::CODE_SALES_REPS_LEDGER)->firstOrFail();

            $representative = SalesRepresentative::create([
                'code'            => trim((string) $validatedData['code']),
                'name'            => trim((string) $validatedData['name']),
                'phone'           => $validatedData['phone'] ?? null,
                'email'           => $validatedData['email'] ?? null,
                'territory'       => $validatedData['territory'] ?? null,
                'commission_rate' => $validatedData['commission_rate'] ?? 0.00,
                'account_id'      => $parentAccount->id,
                'opening_balance' => 0.00,
                'current_balance' => 0.00,
                'is_active'       => array_key_exists('is_active', $validatedData) ? (bool) $validatedData['is_active'] : true,
                'notes'           => $validatedData['notes'] ?? null,
            ]);

            if (isset($validatedData['opening_balance']) && round((float) $validatedData['opening_balance'], 2) != 0.0) {
                $this->openingBalanceService->syncOpeningBalance($representative, (float) $validatedData['opening_balance']);
            }

            $representative->refresh()->load('account')->loadCount('customers');

            return response()->json([
                'success' => true,
                'message' => 'تم إنشاء سجل مندوب المبيعات بنجاح.',
                'data'    => new SalesRepresentativeResource($representative),
            ], 201);
        });
    }

    /**
     * عرض تفاصيل مندوب مبيعات محدد
     */
    public function show(SalesRepresentative $salesRepresentative): JsonResponse
    {
        $salesRepresentative->load('account')->loadCount('customers');

        return response()->json([
            'success' => true,
            'data'    => new SalesRepresentativeResource($salesRepresentative),
        ]);
    }

    /**
     * تحديث بيانات مندوب مبيعات قائم ومزامنة رصيده الافتتاحي عند تعديله
     */
    public function update(UpdateSalesRepresentativeRequest $request, SalesRepresentative $salesRepresentative): JsonResponse
    {
        $validatedData = $request->validated();

        return DB::transaction(function () use ($validatedData, $salesRepresentative) {
            $updatePayload = [];

            foreach (['code', 'name', 'phone', 'email', 'territory', 'notes'] as $field) {
                if (array_key_exists($field, $validatedData)) {
                    $updatePayload[$field] = is_string($validatedData[$field])
                        ? trim($validatedData[$field])
                        : $validatedData[$field];
                }
            }

            if (array_key_exists('commission_rate', $validatedData)) {
                $updatePayload['commission_rate'] = $validatedData['commission_rate'] ?? 0.00;
            }

            if (array_key_exists('is_active', $validatedData)) {
                $updatePayload['is_active'] = (bool) $validatedData['is_active'];
            }

            if (!empty($updatePayload)) {
                $salesRepresentative->update($updatePayload);
            }

            if (array_key_exists('opening_balance', $validatedData) && $validatedData['opening_balance'] !== null) {
                $this->openingBalanceService->syncOpeningBalance($salesRepresentative, (float) $validatedData['opening_balance']);
            }

            $salesRepresentative->refresh()->load('account')->loadCount('customers');

            return response()->json([
                'success' => true,
                'message' => 'تم تحديث بيانات مندوب المبيعات بنجاح.',
                'data'    => new SalesRepresentativeResource($salesRepresentative),
            ]);
        });
    }

    /**
     * حذف مندوب مبيعات ناعماً مع منع الحذف إذا كانت عليه فواتير أو سندات أو قيود غير افتتاحية
     */
    public function destroy(SalesRepresentative $salesRepresentative): JsonResponse
    {
        $hasSales = $salesRepresentative->sales()->exists();
        $hasVouchers = $salesRepresentative->vouchers()->exists();
        $hasOperationalJournalLines = $salesRepresentative->journalLines()
            ->whereHas('journalEntry', function ($q) {
                $q->where('type', '!=', 'opening_balance');
            })
            ->exists();

        if ($hasSales || $hasVouchers || $hasOperationalJournalLines) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن حذف مندوب المبيعات لوجود فواتير أو سندات أو حركات مالية مرتبطة به؛ يمكنك تعطيله بدلاً من الحذف.',
            ], 422);
        }

        return DB::transaction(function () use ($salesRepresentative) {
            $this->openingBalanceService->syncOpeningBalance($salesRepresentative, 0.00);
            $salesRepresentative->customers()->update(['sales_representative_id' => null]);
            $salesRepresentative->delete();

            return response()->json([
                'success' => true,
                'message' => 'تم حذف مندوب المبيعات بنجاح.',
            ]);
        });
    }
}
