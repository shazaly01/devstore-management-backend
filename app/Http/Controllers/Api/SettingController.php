<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Setting\SystemResetRequest;
use App\Http\Requests\Setting\UpdateSettingsRequest;
use App\Http\Requests\Setting\UploadCompanyLogoRequest;
use App\Http\Resources\Api\SettingResource;
use App\Models\ItemBatch;
use App\Models\ItemStock;
use App\Models\Setting;
use App\Services\CompanyLogoService;
use App\Services\SystemResetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class SettingController extends Controller
{
    /**
     * عرض جميع الإعدادات مع إمكانية التصفية حسب التبويب (Group)
     * وإرجاعها كمصفوفة مسطحة ومصفوفة مبوبة لتسهيل بناء شاشات الـ Tabs.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Setting::class);

        $query = Setting::query();

        if ($request->filled('group')) {
            $query->where('group', $request->query('group'));
        }

        $settings = $query->orderBy('group')->orderBy('id')->get();

        return response()->json([
            'data' => SettingResource::collection($settings),
            'grouped' => SettingResource::collection($settings)->groupBy('group'),
        ]);
    }

    /**
     * جلب إعدادات التشغيل العامة غير الحساسة اللازمة للشاشات التشغيلية والطباعة
     * متاحة لجميع المستخدمين المسجلين عبر auth:sanctum دون اشتراط صلاحية setting.view.
     */
    public function runtime(): JsonResponse
    {
        return response()->json([
            'data' => [
                'company_name'                            => Setting::get('company_name'),
                'company_logo'                            => Setting::get('company_logo'),
                'company_phones'                          => Setting::get('company_phones', []),
                'company_address'                         => Setting::get('company_address'),
                'company_tax_number'                      => Setting::get('company_tax_number'),
                'print_invoice_footer_text'               => Setting::get('print_invoice_footer_text'),
                'print_show_tax_number'                   => (bool) Setting::get('print_show_tax_number', false),
                'print_show_phone'                        => (bool) Setting::get('print_show_phone', true),
                'print_receipt_width'                     => (int) Setting::get('print_receipt_width', 80),
                'print_bordered_invoice_enabled'          => (bool) Setting::get('print_bordered_invoice_enabled', false),
                'print_business_activity'                 => Setting::get('print_business_activity'),
                'print_manager_line'                      => Setting::get('print_manager_line'),
                'print_payment_line'                      => Setting::get('print_payment_line'),
                'print_primary_color'                     => Setting::get('print_primary_color'),
                'print_secondary_color'                   => Setting::get('print_secondary_color'),
                'print_amount_in_words'                   => (bool) Setting::get('print_amount_in_words', true),
                'inventory_enable_batches'                => (bool) Setting::get('inventory_enable_batches', false),
                'inventory_expiry_warning_days'           => (int) Setting::get('inventory_expiry_warning_days', 90),
                'inventory_block_expired_sale'            => (bool) Setting::get('inventory_block_expired_sale', true),
                'inventory_blind_count'                   => (bool) Setting::get('inventory_blind_count', false),
                'sales_enable_installments'               => (bool) Setting::get('sales_enable_installments', false),
                'sales_installment_default_interval_days' => (int) Setting::get('sales_installment_default_interval_days', 7),
                'sales_enable_representatives'            => (bool) Setting::get('sales_enable_representatives', false),
            ],
        ]);
    }

    /**
     * بث ملف شعار الشركة مباشرة من التخزين الآمن دون الحاجة لروابط رمزية (Symlinks).
     */
    public function logo(CompanyLogoService $logoService): BinaryFileResponse
    {
        $absolutePath = $logoService->getAbsolutePath();

        if ($absolutePath === null) {
            abort(404, 'شعار الشركة غير متوفر حالياً.');
        }

        return response()->file($absolutePath, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }

    /**
     * رفع ومعالجة شعار الشركة وتحديث سجل الإعدادات.
     */
    public function uploadLogo(UploadCompanyLogoRequest $request, CompanyLogoService $logoService): JsonResponse
    {
        Gate::authorize('update', Setting::class);

        $logoService->upload($request->file('logo'));

        $allSettings = Setting::orderBy('group')->orderBy('id')->get();

        return response()->json([
            'message' => 'تم رفع وتحديث شعار الشركة بنجاح.',
            'data' => SettingResource::collection($allSettings),
            'grouped' => SettingResource::collection($allSettings)->groupBy('group'),
        ]);
    }

    /**
     * حذف شعار الشركة الحالي وإعادة الإعداد إلى القيمة الافتراضية.
     */
    public function deleteLogo(CompanyLogoService $logoService): JsonResponse
    {
        Gate::authorize('update', Setting::class);

        $logoService->delete();

        $allSettings = Setting::orderBy('group')->orderBy('id')->get();

        return response()->json([
            'message' => 'تم حذف شعار الشركة بنجاح.',
            'data' => SettingResource::collection($allSettings),
            'grouped' => SettingResource::collection($allSettings)->groupBy('group'),
        ]);
    }

    /**
     * معاينة أعداد السجلات التي ستُحذف أو تُصفَّر قبل تنفيذ عملية تصفير النظام.
     */
    public function resetPreview(Request $request, SystemResetService $resetService): JsonResponse
    {
        Gate::authorize('reset', Setting::class);

        $validated = $request->validate([
            'mode' => ['required', 'string', Rule::in([
                SystemResetService::MODE_TRANSACTIONS_ONLY,
                SystemResetService::MODE_FULL,
            ])],
        ], [
            'mode.required' => 'وضع التصفير مطلوب.',
            'mode.in'       => 'وضع التصفير يجب أن يكون transactions_only أو full.',
        ]);

        return response()->json([
            'data' => $resetService->preview($validated['mode'], $request->user()),
        ]);
    }

    /**
     * تنفيذ عملية تصفير النظام (جزئي أو كامل) بعد التحقق الثلاثي والنسخ الاحتياطي الإجباري.
     */
    public function reset(SystemResetRequest $request, SystemResetService $resetService): JsonResponse
    {
        Gate::authorize('reset', Setting::class);

        try {
            $result = $resetService->execute(
                (string) $request->validated('mode'),
                $request->user(),
                $request->ip()
            );

            return response()->json([
                'message' => 'تم تنفيذ عملية تصفير النظام بنجاح مع حفظ نسخة احتياطية كاملة.',
                'data'    => $result,
            ]);
        } catch (ConflictHttpException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 409);
        } catch (Throwable $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * جلب تفاصيل إعداد محدد بواسطة المفتاح (Key).
     */
    public function show(string $key): JsonResponse
    {
        $setting = Setting::where('key', $key)->firstOrFail();

        Gate::authorize('view', $setting);

        return response()->json([
            'data' => new SettingResource($setting),
        ]);
    }

    /**
     * تحديث حزمة من الإعدادات دفعة واحدة داخل Database Transaction ذري.
     */
    public function update(UpdateSettingsRequest $request): JsonResponse
    {
        Gate::authorize('update', Setting::class);

        $settingsInput = $request->input('settings');

        DB::transaction(function () use ($settingsInput) {
            $incomingBatchesToggle = $this->extractSettingValue($settingsInput, 'inventory_enable_batches');
            if ($incomingBatchesToggle['found']) {
                $this->assertBatchSystemToggleAllowed(
                    filter_var($incomingBatchesToggle['value'], FILTER_VALIDATE_BOOLEAN)
                );
            }

            if (array_is_list($settingsInput)) {
                foreach ($settingsInput as $item) {
                    if (isset($item['key']) && $item['key'] !== 'company_logo') {
                        Setting::set($item['key'], $item['value'] ?? null);
                    }
                }
            } else {
                foreach ($settingsInput as $key => $value) {
                    if ($key !== 'company_logo') {
                        Setting::set($key, $value);
                    }
                }
            }
        });

        $allSettings = Setting::orderBy('group')->orderBy('id')->get();

        return response()->json([
            'message' => 'تم حفظ وتحديث الإعدادات بنجاح.',
            'data' => SettingResource::collection($allSettings),
            'grouped' => SettingResource::collection($allSettings)->groupBy('group'),
        ]);
    }

    /**
     * استخراج قيمة مفتاح إعداد محدد من مصفوفة المدخلات بصيغتيها (القائمة أو الترابطية)
     *
     * @return array{found: bool, value: mixed}
     */
    protected function extractSettingValue(array $settingsInput, string $targetKey): array
    {
        if (array_is_list($settingsInput)) {
            foreach ($settingsInput as $item) {
                if (is_array($item) && ($item['key'] ?? null) === $targetKey) {
                    return [
                        'found' => true,
                        'value' => $item['value'] ?? null,
                    ];
                }
            }

            return ['found' => false, 'value' => null];
        }

        if (array_key_exists($targetKey, $settingsInput)) {
            return [
                'found' => true,
                'value' => $settingsInput[$targetKey],
            ];
        }

        return ['found' => false, 'value' => null];
    }

    /**
     * حماية المفتاح العام لنظام التشغيلات من التفعيل أو التعطيل العشوائي أثناء وجود أرصدة قائمة
     */
    protected function assertBatchSystemToggleAllowed(bool $newEnabledState): void
    {
        $currentState = (bool) Setting::get('inventory_enable_batches', false);

        if ($newEnabledState === $currentState) {
            return;
        }

        if ($newEnabledState) {
            $hasUnbatchedStock = ItemStock::query()
                ->whereRaw('ABS(item_stocks.current_quantity) > 0.0001')
                ->whereHas('item', function ($q) {
                    $q->where('item_type', '!=', 'service')
                        ->where(function ($compQ) {
                            $compQ->where('is_composite', false)
                                ->orWhereNull('is_composite');
                        })
                        ->where(function ($trackQ) {
                            $trackQ->where('track_batches', true)
                                ->orWhereNull('track_batches');
                        });
                })
                ->whereRaw(
                    'ABS(item_stocks.current_quantity - COALESCE((SELECT SUM(ib.current_quantity) FROM item_batches ib WHERE ib.item_id = item_stocks.item_id AND ib.store_id = item_stocks.store_id AND ib.deleted_at IS NULL), 0)) > 0.0001'
                )
                ->exists();

            if ($hasUnbatchedStock) {
                throw ValidationException::withMessages([
                    'inventory_enable_batches' => [
                        'لا يمكن تفعيل نظام التشغيلات (Batches) لوجود أرصدة مخزنية قائمة لأصناف غير مرتبطة بتشغيلات؛ يرجى تصفير الأرصدة أو البدء بمخازن فارغة أولاً.'
                    ],
                ]);
            }

            return;
        }

        $hasActiveBatchBalance = ItemBatch::query()
            ->whereRaw('ABS(current_quantity) > 0.0001')
            ->exists();

        if ($hasActiveBatchBalance) {
            throw ValidationException::withMessages([
                'inventory_enable_batches' => [
                    'لا يمكن تعطيل نظام التشغيلات (Batches) لوجود أرصدة تشغيلات قائمة في المستودعات؛ يرجى تصفيرها أولاً لحماية تطابق المخزون.'
                ],
            ]);
        }
    }
}