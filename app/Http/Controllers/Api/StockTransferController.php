<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StockTransfer\StoreStockTransferRequest;
use App\Http\Requests\StockTransfer\UpdateStockTransferRequest;
use App\Http\Resources\Api\StockTransferResource;
use App\Models\StockTransfer;
use App\Services\StockTransferService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class StockTransferController extends Controller
{
    protected StockTransferService $transferService;

    public function __construct(StockTransferService $transferService)
    {
        $this->transferService = $transferService;
        $this->authorizeResource(StockTransfer::class, 'stock_transfer');
    }

    /**
     * استعراض قائمة سندات التحويل بين المخازن مع دعم الفلترة وعزل موظفي الفروع
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $relations = [
            'fromStore',
            'toStore',
            'fromCostCenter',
            'toCostCenter',
            'user',
            'confirmer',
            'journalEntry',
        ];

        $query = StockTransfer::with($relations)->withCount('items');

        $direction = $request->filled('direction') ? (string) $request->input('direction') : 'all';
        $this->transferService->applyScopeToQuery($query, $request->user(), $direction);

        if ($request->filled('from_store_id')) {
            $query->where('from_store_id', (int) $request->input('from_store_id'));
        }

        if ($request->filled('to_store_id')) {
            $query->where('to_store_id', (int) $request->input('to_store_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('from_date')) {
            $query->whereDate('transfer_date', '>=', $request->input('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('transfer_date', '<=', $request->input('to_date'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('transfer_number', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%");
            });
        }

        $transfers = $query
            ->latest('transfer_date')
            ->latest('id')
            ->paginate((int) $request->input('per_page', 15));

        return StockTransferResource::collection($transfers)->additional([
            'summary' => [
                'pending_incoming_count' => $this->transferService->countPendingIncoming($request->user()),
            ],
        ]);
    }

    /**
     * إنشاء سند تحويل مخزني جديد (مسودة أو مؤكد ومرحّل مباشرة)
     */
    public function store(StoreStockTransferRequest $request): JsonResponse
    {
        try {
            $transfer = $this->transferService->createTransfer(
                $request->validated(),
                $request->user()->id
            );

            $message = $transfer->isDraft()
                ? 'تم حفظ سند التحويل المخزني في وضع المسودة بنجاح.'
                : 'تم اعتماد التحويل المخزني وتحديث أرصدة المخازن والقيد المالي بنجاح.';

            return response()->json([
                'success' => true,
                'message' => $message,
                'data'    => new StockTransferResource($transfer),
            ], 201);
        } catch (ValidationException $e) {
            $firstMessage = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return response()->json([
                'success' => false,
                'message' => $firstMessage,
                'errors'  => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'فشلت عملية حفظ سند التحويل المخزني: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * عرض تفاصيل سند تحويل مخزني محدد مع كافة أسطره وتوزيعات التشغيلات (إن كانت مفعّلة)
     */
    public function show(Request $request, StockTransfer $stockTransfer): JsonResponse
    {
        $this->assertUserCanViewTransfer($request, $stockTransfer);

        $stockTransfer->load($this->transferService->displayRelations());

        return response()->json([
            'success' => true,
            'data'    => new StockTransferResource($stockTransfer),
        ]);
    }

    /**
     * تعديل سند تحويل قائم (مسودة / ترقية إلى مؤكد / مؤكد مع إعادة بناء الأثر المخزني والمالي)
     */
    public function update(UpdateStockTransferRequest $request, StockTransfer $stockTransfer): JsonResponse
    {
        $this->assertUserCanMutateTransfer($request, $stockTransfer);

        try {
            $updated = $this->transferService->updateTransfer(
                $stockTransfer,
                $request->validated(),
                $request->user()->id
            );

            $message = $updated->isDraft()
                ? 'تم تحديث مسودة سند التحويل المخزني بنجاح.'
                : 'تم تحديث سند التحويل المخزني ومزامنة أرصدة المخازن والقيد المالي بنجاح.';

            return response()->json([
                'success' => true,
                'message' => $message,
                'data'    => new StockTransferResource($updated),
            ]);
        } catch (ValidationException $e) {
            $firstMessage = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return response()->json([
                'success' => false,
                'message' => $firstMessage,
                'errors'  => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'فشلت عملية تعديل سند التحويل المخزني: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * اعتماد وترحيل مسودة تحويل مخزني إلى سند مؤكد (متاح للمخزن/الفرع المستلم أو المدير غير المقيّد)
     */
    public function confirm(Request $request, StockTransfer $stockTransfer): JsonResponse
    {
        $this->authorize('confirm', $stockTransfer);
        $this->assertUserCanConfirmTransfer($request, $stockTransfer);

        try {
            $confirmed = $this->transferService->confirmTransfer(
                $stockTransfer,
                $request->user()->id
            );

            return response()->json([
                'success' => true,
                'message' => 'تم اعتماد سند التحويل المخزني وترحيل حركاته وقيده بنجاح.',
                'data'    => new StockTransferResource($confirmed),
            ]);
        } catch (ValidationException $e) {
            $firstMessage = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return response()->json([
                'success' => false,
                'message' => $firstMessage,
                'errors'  => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'فشلت عملية اعتماد سند التحويل المخزني: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * حذف سند تحويل مخزني ناعماً وعكس كامل أثره المخزني والمالي (إن كان مؤكداً)
     */
    public function destroy(Request $request, StockTransfer $stockTransfer): JsonResponse
    {
        $this->assertUserCanMutateTransfer($request, $stockTransfer);

        try {
            $this->transferService->deleteTransfer($stockTransfer);

            return response()->json([
                'success' => true,
                'message' => 'تم حذف سند التحويل المخزني بنجاح.',
            ]);
        } catch (ValidationException $e) {
            $firstMessage = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return response()->json([
                'success' => false,
                'message' => $firstMessage,
                'errors'  => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'فشلت عملية حذف سند التحويل المخزني: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * السماح للمستخدم المقيّد بمخزن أو مركز تكلفة بعرض التحويلات الصادرة أو الواردة لنطاقه فقط
     */
    private function assertUserCanViewTransfer(Request $request, StockTransfer $stockTransfer): void
    {
        if (!$this->transferService->userCanViewTransfer($request->user(), $stockTransfer)) {
            abort(403, 'عفواً، لا يمكنك استعراض سند تحويل لا يخص مخزنك أو مركز التكلفة الخاص بك.');
        }
    }

    /**
     * قصر التعديل والحذف للمستخدم المقيّد على المسودات الصادرة من نطاقه فقط ومنعهما بعد تأكيد الاستلام
     */
    private function assertUserCanMutateTransfer(Request $request, StockTransfer $stockTransfer): void
    {
        $user = $request->user();
        $scope = $this->transferService->resolveUserTransferScope($user);

        if (!$scope['is_unscoped'] && $stockTransfer->isConfirmed()) {
            abort(403, 'لا يمكن تعديل أو حذف سند تحويل بعد تأكيد استلامه؛ يرجى إنشاء تحويل عكسي أو سند تحويل جديد.');
        }

        if (!$this->transferService->userOwnsTransferSource($user, $stockTransfer)) {
            abort(403, 'عفواً، لا يمكنك تعديل أو حذف سند تحويل صادر من مخزن أو فرع آخر.');
        }
    }

    /**
     * قصر تأكيد الاستلام للمستخدم المقيّد على التحويلات الواردة إلى مخزنه أو مركز تكلفته فقط
     */
    private function assertUserCanConfirmTransfer(Request $request, StockTransfer $stockTransfer): void
    {
        if (!$this->transferService->userOwnsTransferDestination($request->user(), $stockTransfer)) {
            abort(403, 'عفواً، تأكيد استلام هذا التحويل مقتصر على المخزن أو الفرع المستلم فقط.');
        }
    }
}
