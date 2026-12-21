<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\FiscalYear\StoreFiscalYearRequest;
use App\Http\Requests\FiscalYear\UpdateFiscalYearRequest;
use App\Http\Resources\Api\FiscalYearResource;
use App\Models\FiscalYear;
use App\Services\FiscalYearService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class FiscalYearController extends Controller
{
    public function __construct(
        protected FiscalYearService $fiscalYearService
    ) {
        $this->authorizeResource(FiscalYear::class, 'fiscal_year');
    }

    /**
     * عرض قائمة السنوات المالية مع عدد القيود المرتبطة بكل سنة
     */
    public function index(Request $request): JsonResponse
    {
        $fiscalYears = FiscalYear::with(['closedByUser', 'closingJournalEntry'])
            ->withCount('journalEntries')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->orderByDesc('start_date')
            ->get();

        return response()->json([
            'success' => true,
            'data'    => FiscalYearResource::collection($fiscalYears),
        ]);
    }

    /**
     * إنشاء سنة مالية جديدة وربط القيود السابقة الواقعة في نطاقها تلقائياً
     */
    public function store(StoreFiscalYearRequest $request): JsonResponse
    {
        $fiscalYear = $this->fiscalYearService->createFiscalYear(
            $request->validated(),
            $request->user()?->id
        );

        return response()->json([
            'success' => true,
            'message' => 'تم إنشاء السنة المالية بنجاح.',
            'data'    => new FiscalYearResource($fiscalYear),
        ], 201);
    }

    /**
     * عرض تفاصيل سنة مالية محددة
     */
    public function show(FiscalYear $fiscalYear): JsonResponse
    {
        $fiscalYear->load(['closedByUser', 'closingJournalEntry'])->loadCount('journalEntries');

        return response()->json([
            'success' => true,
            'data'    => new FiscalYearResource($fiscalYear),
        ]);
    }

    /**
     * تحديث بيانات سنة مالية قائمة
     */
    public function update(UpdateFiscalYearRequest $request, FiscalYear $fiscalYear): JsonResponse
    {
        $updated = $this->fiscalYearService->updateFiscalYear(
            $fiscalYear,
            $request->validated(),
            $request->user()?->id
        );

        return response()->json([
            'success' => true,
            'message' => 'تم تحديث بيانات السنة المالية بنجاح.',
            'data'    => new FiscalYearResource($updated),
        ]);
    }

    /**
     * حذف سنة مالية ناعماً (متاح فقط للسنوات المفتوحة غير المرتبطة بقيود)
     */
    public function destroy(FiscalYear $fiscalYear): JsonResponse
    {
        $this->fiscalYearService->deleteFiscalYear($fiscalYear);

        return response()->json([
            'success' => true,
            'message' => 'تم حذف السنة المالية بنجاح.',
        ]);
    }

    /**
     * معاينة جاهزية إغلاق السنة المالية والأرباح/الخسائر المتوقعة والمسودات المعلقة
     */
    public function closingPreview(FiscalYear $fiscalYear): JsonResponse
    {
        $this->authorize('close', $fiscalYear);

        $preview = $this->fiscalYearService->getClosingPreview($fiscalYear);

        return response()->json([
            'success' => true,
            'data'    => $preview,
        ]);
    }

    /**
     * إغلاق السنة المالية مع أخذ نسخة احتياطية مميزة ومحمية قبل الترحيل
     */
    public function close(Request $request, FiscalYear $fiscalYear): JsonResponse
    {
        $this->authorize('close', $fiscalYear);

        try {
            $closed = $this->fiscalYearService->closeFiscalYear(
                $fiscalYear,
                $request->user()?->id
            );
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }

        $backupFile = $closed->getAttribute('pre_close_backup_file');
        $message = $backupFile
            ? "تم أخذ نسخة احتياطية مميزة ({$backupFile}) وإغلاق السنة المالية بنجاح."
            : 'تم إغلاق السنة المالية بنجاح.';

        return response()->json([
            'success'     => true,
            'message'     => $message,
            'backup_file' => $backupFile,
            'data'        => new FiscalYearResource($closed),
        ]);
    }

    /**
     * إعادة فتح سنة مالية مغلقة
     */
    public function reopen(FiscalYear $fiscalYear): JsonResponse
    {
        $this->authorize('reopen', $fiscalYear);

        $reopened = $this->fiscalYearService->reopenFiscalYear($fiscalYear);

        return response()->json([
            'success' => true,
            'message' => 'تم إعادة فتح السنة المالية بنجاح.',
            'data'    => new FiscalYearResource($reopened),
        ]);
    }
}
