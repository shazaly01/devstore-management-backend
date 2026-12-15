<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\JournalEntry\StoreJournalEntryRequest;
use App\Http\Requests\JournalEntry\UpdateJournalEntryRequest;
use App\Http\Resources\Api\JournalEntryResource;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Services\JournalEntryService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Exception;

class JournalEntryController extends Controller
{
    protected JournalEntryService $journalService;

    public function __construct(JournalEntryService $journalService)
    {
        $this->journalService = $journalService;

        // تطبيق حماية الصلاحيات المعتمدة على Spatie عبر الـ Policy تلقائياً
        $this->authorizeResource(JournalEntry::class, 'journal_entry');
    }

    /**
     * عرض قائمة القيود والسندات المالية (دفتر اليومية) مع الفلترة الزمنية ومجاميع الفترة
     */
    public function index(Request $request): JsonResponse
    {
        $userCostCenterId = $request->user()?->cost_center_id;
        $effectiveCostCenterId = $userCostCenterId
            ? (int) $userCostCenterId
            : ($request->filled('cost_center_id') ? $request->integer('cost_center_id') : null);

        $fromDate = $request->filled('from_date') ? Carbon::parse($request->input('from_date'))->toDateString() : null;
        $toDate = $request->filled('to_date') ? Carbon::parse($request->input('to_date'))->toDateString() : null;
        $entryType = $request->filled('type') ? trim((string) $request->input('type')) : null;
        $accountId = $request->filled('account_id') ? $request->integer('account_id') : null;
        $search = $request->filled('search') ? trim((string) $request->input('search')) : null;
        $perPage = min(max((int) $request->input('per_page', 50), 1), 200);
        $sortDir = strtolower((string) $request->input('sort', 'desc')) === 'asc' ? 'asc' : 'desc';

        $baseQuery = JournalEntry::query()
            ->when($request->filled('fiscal_year_id'), fn ($q) => $q->where('fiscal_year_id', $request->integer('fiscal_year_id')))
            ->when($fromDate, fn ($q) => $q->whereDate('entry_date', '>=', $fromDate))
            ->when($toDate, fn ($q) => $q->whereDate('entry_date', '<=', $toDate))
            ->when($entryType, fn ($q) => $q->where('type', $entryType))
            ->when($accountId, function ($q) use ($accountId) {
                $q->whereHas('lines', fn ($lineQ) => $lineQ->where('account_id', $accountId));
            })
            ->when($effectiveCostCenterId, function ($q) use ($effectiveCostCenterId) {
                $q->whereHas('lines', fn ($lineQ) => $lineQ->where('cost_center_id', $effectiveCostCenterId));
            })
            ->when($search, function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('entry_number', 'like', "%{$search}%")
                        ->orWhere('notes', 'like', "%{$search}%")
                        ->orWhereHas('lines', fn ($lineQ) => $lineQ->where('line_notes', 'like', "%{$search}%"));
                });
            });

        $totalsRow = JournalEntryLine::query()
            ->whereIn('journal_entry_id', (clone $baseQuery)->select('id'))
            ->when($effectiveCostCenterId, fn ($q) => $q->where('cost_center_id', $effectiveCostCenterId))
            ->selectRaw('COALESCE(SUM(debit), 0) as total_debit, COALESCE(SUM(credit), 0) as total_credit')
            ->first();

        $totalDebit = round((float) ($totalsRow->total_debit ?? 0), 2);
        $totalCredit = round((float) ($totalsRow->total_credit ?? 0), 2);
        $entriesCount = (clone $baseQuery)->count();

        // تفعيل الـ Eager Loading لعلاقة الـ subLedger لمنع استعلامات N+1 المتكررة وحماية الـ RAM
        $entries = (clone $baseQuery)
            ->with(['lines.account', 'lines.costCenter', 'lines.subLedger', 'user', 'fiscalYear'])
            ->orderBy('entry_date', $sortDir)
            ->orderBy('id', $sortDir)
            ->paginate($perPage);

        $totals = [
            'entries_count' => $entriesCount,
            'total_debit'   => $totalDebit,
            'total_credit'  => $totalCredit,
            'is_balanced'   => $totalDebit === $totalCredit,
        ];

        return response()->json([
            'success'      => true,
            'data'         => JournalEntryResource::collection($entries)->response()->getData(true),
            'totals'       => $totals,
            'grandSummary' => $totals,
        ]);
    }

    /**
     * إنشاء قيد أو سند مالي جديد وتمريره للخدمة لتحديث الأرصدة
     */
    public function store(StoreJournalEntryRequest $request): JsonResponse
    {
        try {
            // تفويض العملية بالكامل لطبقة المعاملات المحمية في الـ Service مع توليد رقم القيد اليدوي دائماً من الباك إند
            $payload = $request->validated();
            unset($payload['entry_number']);

            $journalEntry = $this->journalService->createEntry($payload);

            return response()->json([
                'success' => true,
                'message' => 'تم تسجيل القيد المالي وتحديث أرصدة الحسابات بنجاح.',
                'data'    => new JournalEntryResource($journalEntry->load(['lines.account', 'lines.costCenter', 'lines.subLedger', 'fiscalYear']))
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
                'message' => 'فشلت عملية تسجيل القيد المالي: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * عرض تفاصيل قيد أو سند مالي محدد
     */
    public function show(Request $request, JournalEntry $journalEntry): JsonResponse
    {
        $this->assertUserCanAccessEntry($request, $journalEntry);

        return response()->json([
            'success' => true,
            'data'    => new JournalEntryResource($journalEntry->load(['lines.account', 'lines.costCenter', 'lines.subLedger', 'user', 'fiscalYear']))
        ]);
    }

    /**
     * تعديل القيد المالي
     */
    public function update(UpdateJournalEntryRequest $request, JournalEntry $journalEntry): JsonResponse
    {
        $this->assertUserCanAccessEntry($request, $journalEntry);

        try {
            // استدعاء الخدمة المحدثة لتطبيق استراتيجية مسح الأثر والتصعيد الذكي للحسابات العكسية
            $updatedEntry = $this->journalService->updateEntry($journalEntry, $request->validated());

            return response()->json([
                'success' => true,
                'message' => 'تم تعديل القيد المالي وإعادة احتساب الأرصدة بنجاح.',
                'data'    => new JournalEntryResource($updatedEntry->load(['lines.account', 'lines.costCenter', 'lines.subLedger', 'fiscalYear']))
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
                'message' => $e->getMessage()
            ], 422);
        }
    }

    /**
     * حذف قيد مالي وعكس أثره تماماً
     */
    public function destroy(Request $request, JournalEntry $journalEntry): JsonResponse
    {
        $this->assertUserCanAccessEntry($request, $journalEntry);

        try {
            $this->journalService->deleteEntry($journalEntry);

            return response()->json([
                'success' => true,
                'message' => 'تم حذف القيد المالي وعكس أثره من الحسابات بنجاح.'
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
                'message' => 'فشلت عملية حذف القيد: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * منع موظف الفرع المربوط بمركز تكلفة من الوصول لقيود فرع آخر
     */
    private function assertUserCanAccessEntry(Request $request, JournalEntry $journalEntry): void
    {
        $userCostCenterId = $request->user()?->cost_center_id;
        if ($userCostCenterId && !$journalEntry->lines()->where('cost_center_id', (int) $userCostCenterId)->exists()) {
            abort(403, 'عفواً، لا يمكنك الوصول إلى قيود تابعة لمركز تكلفة آخر.');
        }
    }
}
