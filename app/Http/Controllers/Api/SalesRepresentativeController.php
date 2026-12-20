<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SalesRepresentative\StoreSalesRepresentativeRequest;
use App\Http\Requests\SalesRepresentative\UpdateSalesRepresentativeRequest;
use App\Http\Resources\Api\SalesRepresentativeResource;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\SalesRepresentative;
use App\Models\Voucher;
use App\Services\SubLedgerOpeningBalanceService;
use Carbon\Carbon;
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
            ->when($request->boolean('active_only'), fn($q) => $q->active())
            ->when(
                $request->has('is_active') && $request->input('is_active') !== null && $request->input('is_active') !== '',
                fn($q) => $q->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN))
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
     * إنشاء مندوب مبيعات جديد وتوليد كوده تلقائياً وربطه بالحساب التجميعي (2105) ومزامنة الرصيد الافتتاحي إن وُجد
     */
    public function store(StoreSalesRepresentativeRequest $request): JsonResponse
    {
        $validatedData = $request->validated();

        return DB::transaction(function () use ($validatedData) {
            $parentAccount = Account::where('code', Account::CODE_SALES_REPS_LEDGER)
                ->lockForUpdate()
                ->firstOrFail();

            $representative = SalesRepresentative::create([
                'code'            => SalesRepresentative::generateNextCode(),
                'name'            => trim((string) $validatedData['name']),
                'phone'           => $validatedData['phone'] ?? null,
                'email'           => $validatedData['email'] ?? null,
                'territory'             => $validatedData['territory'] ?? null,
                'commission_rate'       => $validatedData['commission_rate'] ?? 0.00,
                'sales_commission_rate' => $validatedData['sales_commission_rate'] ?? 0.00,
                'account_id'            => $parentAccount->id,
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
     * عرض ملف وحساب المندوب التفصيلي: ملخص الحساب، سجل السدادات والسلف، مصادر العمولات، والعملاء المسندين
     */
    public function statement(Request $request, SalesRepresentative $salesRepresentative): JsonResponse
    {
        $this->authorize('view', $salesRepresentative);

        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date'   => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $fromDate = !empty($validated['from_date']) ? Carbon::parse($validated['from_date'])->startOfDay() : null;
        $toDate = !empty($validated['to_date']) ? Carbon::parse($validated['to_date'])->endOfDay() : null;

        $salesRepresentative->load('account')->loadCount('customers');

        // 1. سجل السدادات والسلف (سندات الصرف والقبض المؤكدة المباشرة على حساب المندوب)
        $settlementsQuery = Voucher::query()
            ->confirmed()
            ->with(['treasury:id,name', 'bank:id,name', 'fundAccount:id,name', 'user:id,full_name'])
            ->where('sub_ledger_type', SalesRepresentative::class)
            ->where('sub_ledger_id', $salesRepresentative->id);

        if ($fromDate) {
            $settlementsQuery->where('voucher_date', '>=', $fromDate);
        }
        if ($toDate) {
            $settlementsQuery->where('voucher_date', '<=', $toDate);
        }

        $settlements = $settlementsQuery
            ->orderByDesc('voucher_date')
            ->orderByDesc('id')
            ->get()
            ->map(function (Voucher $v) {
                $fundName = $v->treasury?->name ?? $v->bank?->name ?? $v->fundAccount?->name ?? '-';
                $paymentMethodLbl = match ($v->payment_method) {
                    'cash' => 'نقدي (خزينة)',
                    'bank', 'card', 'bank_transfer' => 'بنكي / تحويل',
                    default => $v->payment_method ?? '-',
                };

                return [
                    'id'                 => $v->id,
                    'voucher_number'     => $v->voucher_number,
                    'voucher_type'       => $v->voucher_type,
                    'voucher_type_lbl'   => $v->voucher_type === 'payment' ? 'صرف مستحقات / سلفة' : 'استرداد سلفة / قبض',
                    'voucher_date'       => $v->voucher_date?->format('Y-m-d'),
                    'amount'             => round((float) $v->amount, 2),
                    'payment_method'     => $v->payment_method,
                    'payment_method_lbl' => $paymentMethodLbl,
                    'fund_name'          => $fundName,
                    'notes'              => $v->notes,
                    'user_name'          => $v->user?->full_name ?? '-',
                ];
            })
            ->values();

        // 2. مصادر العمولات: فواتير البيع والمرتجعات المؤكدة (كمندوب بيع أو كمندوب تحصيل فوري)
        $repId = (int) $salesRepresentative->id;
        $salesQuery = Sale::query()
            ->confirmed()
            ->with(['customer:id,name'])
            ->where(function ($q) use ($repId) {
                $q->where('sales_representative_id', $repId)
                    ->orWhere('collection_representative_id', $repId);
            })
            ->select([
                'id',
                'invoice_number',
                'invoice_type',
                'invoice_date',
                'payment_type',
                'grand_total',
                'cash_amount',
                'bank_amount',
                'sales_representative_id',
                'sales_commission_rate',
                'sales_commission_amount',
                'collection_representative_id',
                'commission_rate',
                'commission_amount',
                'customer_id',
                'notes',
            ]);

        if ($fromDate) {
            $salesQuery->where('invoice_date', '>=', $fromDate);
        }
        if ($toDate) {
            $salesQuery->where('invoice_date', '<=', $toDate);
        }

        $sales = $salesQuery->orderByDesc('invoice_date')->orderByDesc('id')->get();

        // 3. مصادر العمولات: سندات قبض العملاء المؤكدة والمحصّلة عبر المندوب
        $receiptsQuery = Voucher::query()
            ->confirmed()
            ->with(['subLedger'])
            ->where('voucher_type', 'receipt')
            ->where('sub_ledger_type', Customer::class)
            ->where('sales_representative_id', $salesRepresentative->id)
            ->select([
                'id',
                'voucher_number',
                'voucher_date',
                'amount',
                'commission_rate',
                'commission_amount',
                'payment_method',
                'notes',
                'sub_ledger_type',
                'sub_ledger_id',
            ]);

        if ($fromDate) {
            $receiptsQuery->where('voucher_date', '>=', $fromDate);
        }
        if ($toDate) {
            $receiptsQuery->where('voucher_date', '<=', $toDate);
        }

        $receipts = $receiptsQuery->orderByDesc('voucher_date')->orderByDesc('id')->get();

        $totalSalesAmount = 0.0;
        $totalReturnsAmount = 0.0;
        $totalCollectedAmount = 0.0;
        $earnedSalesCommission = 0.0;
        $earnedCollectionCommission = 0.0;
        $earnedCommission = 0.0;

        $commissionItems = collect();

        foreach ($sales as $sale) {
            $isReturn = $sale->invoice_type === 'return';
            $grandTotal = round((float) $sale->grand_total, 2);
            $isSalesRep = (int) $sale->sales_representative_id === $repId;
            $isCollectorRep = (int) $sale->collection_representative_id === $repId;

            if ($isReturn) {
                if ($isSalesRep) {
                    $totalReturnsAmount += $grandTotal;
                }
                $collected = ($isCollectorRep && in_array($sale->payment_type, ['cash', 'card'], true)) ? -$grandTotal : 0.0;
                $signedSalesComm = $isSalesRep ? -round((float) ($sale->sales_commission_amount ?? 0), 2) : 0.0;
                $signedCollectionComm = $isCollectorRep ? -round((float) ($sale->commission_amount ?? 0), 2) : 0.0;
            } else {
                if ($isSalesRep) {
                    $totalSalesAmount += $grandTotal;
                }
                if ($isCollectorRep) {
                    if ($sale->cash_amount !== null || $sale->bank_amount !== null) {
                        $collected = round((float) ($sale->cash_amount ?? 0) + (float) ($sale->bank_amount ?? 0), 2);
                    } elseif (in_array($sale->payment_type, ['cash', 'card'], true)) {
                        $collected = $grandTotal;
                    } else {
                        $collected = 0.0;
                    }
                } else {
                    $collected = 0.0;
                }
                $signedSalesComm = $isSalesRep ? round((float) ($sale->sales_commission_amount ?? 0), 2) : 0.0;
                $signedCollectionComm = $isCollectorRep ? round((float) ($sale->commission_amount ?? 0), 2) : 0.0;
            }

            $signedTotalComm = round($signedSalesComm + $signedCollectionComm, 2);

            $totalCollectedAmount += $collected;
            $earnedSalesCommission += $signedSalesComm;
            $earnedCollectionCommission += $signedCollectionComm;
            $earnedCommission += $signedTotalComm;

            if ($isSalesRep && $isCollectorRep) {
                $commissionType = 'both';
                $commissionTypeLbl = 'عمولة بيع + تحصيل فوري';
            } elseif ($isSalesRep) {
                $commissionType = 'sales';
                $commissionTypeLbl = 'عمولة بيع (إصدار فاتورة)';
            } else {
                $commissionType = 'collection';
                $commissionTypeLbl = 'عمولة تحصيل فوري';
            }

            $salesRateDisplay = $isSalesRep ? round((float) ($sale->sales_commission_rate ?? 0), 2) : 0.0;
            $collectionRateDisplay = $isCollectorRep ? round((float) ($sale->commission_rate ?? 0), 2) : 0.0;
            $effectiveRateDisplay = $isCollectorRep && !$isSalesRep
                ? $collectionRateDisplay
                : ($isSalesRep && !$isCollectorRep ? $salesRateDisplay : round($salesRateDisplay + $collectionRateDisplay, 2));

            $commissionItems->push([
                'source_type'                => $isReturn ? 'return' : 'sale',
                'source_type_lbl'            => $isReturn ? 'مرتجع مبيعات' : 'فاتورة مبيعات',
                'commission_type'            => $commissionType,
                'commission_type_lbl'        => $commissionTypeLbl,
                'source_id'                  => $sale->id,
                'document_number'            => $sale->invoice_number,
                'date'                       => $sale->invoice_date ? Carbon::parse($sale->invoice_date)->format('Y-m-d') : null,
                'customer_name'              => $sale->customer?->name ?? 'عميل نقدي',
                'invoice_total'              => $grandTotal,
                'collected_amount'           => round($collected, 2),
                'sales_commission_rate'      => $salesRateDisplay,
                'sales_commission_amount'    => round($signedSalesComm, 2),
                'collection_commission_rate' => $collectionRateDisplay,
                'collection_commission_amount' => round($signedCollectionComm, 2),
                'commission_rate'            => $effectiveRateDisplay,
                'commission_amount'          => $signedTotalComm,
                'notes'                      => $sale->notes,
            ]);
        }

        foreach ($receipts as $voucher) {
            $collected = round((float) $voucher->amount, 2);
            $comm = round((float) ($voucher->commission_amount ?? 0), 2);
            $vRate = round((float) ($voucher->commission_rate ?? 0), 2);

            $totalCollectedAmount += $collected;
            $earnedCollectionCommission += $comm;
            $earnedCommission += $comm;

            $commissionItems->push([
                'source_type'                  => 'receipt_voucher',
                'source_type_lbl'              => 'سند قبض تحصيل',
                'commission_type'              => 'collection',
                'commission_type_lbl'          => 'عمولة تحصيل (سند قبض)',
                'source_id'                    => $voucher->id,
                'document_number'              => $voucher->voucher_number,
                'date'                         => $voucher->voucher_date?->format('Y-m-d'),
                'customer_name'                => $voucher->subLedger?->name ?? '-',
                'invoice_total'                => $collected,
                'collected_amount'             => $collected,
                'sales_commission_rate'        => 0.0,
                'sales_commission_amount'      => 0.0,
                'collection_commission_rate'   => $vRate,
                'collection_commission_amount' => $comm,
                'commission_rate'              => $vRate,
                'commission_amount'            => $comm,
                'notes'                        => $voucher->notes,
            ]);
        }

        $commissionItems = $commissionItems
            ->sortByDesc(fn($row) => ($row['date'] ?? '0000-00-00') . '-' . str_pad((string) $row['source_id'], 10, '0', STR_PAD_LEFT))
            ->values();

        // 4. العملاء المسندون للمندوب
        $customers = $salesRepresentative->customers()
            ->select(['id', 'name', 'phone', 'credit_limit', 'current_balance'])
            ->orderBy('name')
            ->get()
            ->map(fn($c) => [
                'id'              => $c->id,
                'name'            => $c->name,
                'phone'           => $c->phone,
                'credit_limit'    => round((float) ($c->credit_limit ?? 0), 2),
                'current_balance' => round((float) ($c->current_balance ?? 0), 2),
            ])
            ->values();

        $totalPaidOut = round((float) $settlements->where('voucher_type', 'payment')->sum('amount'), 2);
        $totalRecovered = round((float) $settlements->where('voucher_type', 'receipt')->sum('amount'), 2);

        return response()->json([
            'success' => true,
            'data'    => [
                'representative'   => new SalesRepresentativeResource($salesRepresentative),
                'summary'          => [
                    'opening_balance'        => round((float) $salesRepresentative->opening_balance, 2),
                    'current_balance'        => round((float) $salesRepresentative->current_balance, 2),
                    'total_sales_amount'     => round($totalSalesAmount, 2),
                    'total_returns_amount'   => round($totalReturnsAmount, 2),
                    'net_sales'              => round($totalSalesAmount - $totalReturnsAmount, 2),
                    'total_collected_amount'       => round($totalCollectedAmount, 2),
                    'earned_sales_commission'      => round($earnedSalesCommission, 2),
                    'earned_collection_commission' => round($earnedCollectionCommission, 2),
                    'earned_commission'            => round($earnedCommission, 2),
                    'total_paid_out'         => $totalPaidOut,
                    'total_recovered'        => $totalRecovered,
                    'net_paid_out'           => round($totalPaidOut - $totalRecovered, 2),
                    'customers_count'        => $customers->count(),
                    'settlements_count'      => $settlements->count(),
                    'commission_items_count' => $commissionItems->count(),
                ],
                'settlements'      => $settlements,
                'commission_items' => $commissionItems,
                'customers'        => $customers,
            ],
        ]);
    }

    /**
     * تحديث بيانات مندوب مبيعات قائم ومزامنة رصيده الافتتاحي عند تعديله (دون السماح بتغيير الكود)
     */
    public function update(UpdateSalesRepresentativeRequest $request, SalesRepresentative $salesRepresentative): JsonResponse
    {
        $validatedData = $request->validated();

        return DB::transaction(function () use ($validatedData, $salesRepresentative) {
            $updatePayload = [];

            foreach (['name', 'phone', 'email', 'territory', 'notes'] as $field) {
                if (array_key_exists($field, $validatedData)) {
                    $updatePayload[$field] = is_string($validatedData[$field])
                        ? trim($validatedData[$field])
                        : $validatedData[$field];
                }
            }

            if (array_key_exists('commission_rate', $validatedData)) {
                $updatePayload['commission_rate'] = $validatedData['commission_rate'] ?? 0.00;
            }

            if (array_key_exists('sales_commission_rate', $validatedData)) {
                $updatePayload['sales_commission_rate'] = $validatedData['sales_commission_rate'] ?? 0.00;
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
        $hasCollectedSales = $salesRepresentative->collectedSales()->exists();
        $hasVouchers = $salesRepresentative->vouchers()->exists();
        $hasOperationalJournalLines = $salesRepresentative->journalLines()
            ->whereHas('journalEntry', function ($q) {
                $q->where('type', '!=', 'opening_balance');
            })
            ->exists();

        if ($hasSales || $hasCollectedSales || $hasVouchers || $hasOperationalJournalLines) {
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
