<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Category;
use App\Models\Item;
use App\Models\ItemBarcode;
use App\Models\Unit;
use App\Models\User;
use App\Services\ItemService;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\PendingActionStoreService;
use App\Services\WhatsApp\WhatsAppCatalogMatcherService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Throwable;

class CreateItemDraftWhatsAppHandler implements QueryHandlerInterface
{
    protected PendingActionStoreService $pendingActions;
    protected WhatsAppCatalogMatcherService $matcher;

    public function __construct(
        protected ItemService $itemService,
        ?PendingActionStoreService $pendingActions = null,
        ?WhatsAppCatalogMatcherService $matcher = null
    ) {
        $this->pendingActions = $pendingActions ?? app(PendingActionStoreService::class);
        $this->matcher        = $matcher ?? app(WhatsAppCatalogMatcherService::class);
    }

    public function getIntentName(): string
    {
        return 'create_item_draft';
    }

    public function getDescription(): string
    {
        return 'إضافة صنف جديد (غير مفعّل للمراجعة أو مفعّل للمدير عند اكتمال البيانات) عبر الواتساب مع ربط التصنيف ومنع التكرار.';
    }

    public function handle(array $parsedIntent): string
    {
        /** @var User|null $user */
        $user = $parsedIntent['user'] ?? null;
        if (!$user) {
            return '⛔ لإضافة أصناف جديدة عبر الواتساب، يجب أولاً ربط رقم هاتفك بحساب مستخدم داخل النظام.';
        }

        // تنفيذ الحفظ الفعلي بعد تأكيد المستخدم (مع خيار التفعيل الفوري إن كان مصرحاً ومكتملاً)
        if (!empty($parsedIntent['confirmed_item']) && is_array($parsedIntent['confirmed_item'])) {
            $activate = !empty($parsedIntent['activate_immediately']);
            return $this->persistConfirmedItem($user, $parsedIntent['confirmed_item'], $activate);
        }

        $senderPhone   = trim((string) ($parsedIntent['sender_phone'] ?? ''));
        $inputSource   = (string) ($parsedIntent['_input_source'] ?? 'text');
        $name          = trim((string) ($parsedIntent['item_name'] ?? ''));
        $barcode       = $this->cleanBarcode($parsedIntent['barcode'] ?? null);
        $categoryQuery = trim((string) ($parsedIntent['category_name'] ?? ''));
        $unitQuery     = trim((string) ($parsedIntent['unit_name'] ?? ''));
        $cost          = isset($parsedIntent['cost']) && is_numeric($parsedIntent['cost']) && (float) $parsedIntent['cost'] >= 0
            ? round((float) $parsedIntent['cost'], 2)
            : 0.0;
        $sellingPrice  = isset($parsedIntent['selling_price']) && is_numeric($parsedIntent['selling_price']) && (float) $parsedIntent['selling_price'] >= 0
            ? round((float) $parsedIntent['selling_price'], 2)
            : 0.0;
        $expiryDate    = $this->parseDate($parsedIntent['expiry_date'] ?? null);
        $itemType      = in_array($parsedIntent['item_type'] ?? '', ['product', 'service', 'raw_material'], true)
            ? (string) $parsedIntent['item_type']
            : 'product';
        $currency      = (string) config('app.currency', 'SDG');

        if ($name === '') {
            return "⚠️ لإضافة صنف جديد، يرجى إرسال *صورة واضحة للعبوة* أو كتابة *اسم الصنف*.\n\n"
                . "📌 *مثال:*\n"
                . "`صنف جديد: كريم سيرافي 340 جم، تصنيف العناية بالبشرة، علبة، التكلفة 12000، البيع 16500`";
        }

        // 1. فحص منع التكرار: الباركود أولاً ثم الاسم المطابق
        if ($barcode !== null) {
            $existingBarcode = ItemBarcode::query()->with('item')->where('barcode', $barcode)->first();
            if ($existingBarcode && $existingBarcode->item) {
                return "⚠️ هذا الباركود (`{$barcode}`) مسجل مسبقاً للصنف: *{$existingBarcode->item->name}*.\n"
                    . 'لم تتم الإضافة لمنع التكرار.';
            }
        }

        $exactDuplicate = Item::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name, 'UTF-8')])
            ->first();
        if ($exactDuplicate) {
            return "⚠️ يوجد صنف مسجل مسبقاً بنفس الاسم: *{$exactDuplicate->name}*.\n"
                . 'لم تتم الإضافة لمنع التكرار.';
        }

        // فحص تشابه قوي للتنبيه فقط في المعاينة
        $similarMatch   = $this->matcher->findItem($name);
        $similarWarning = null;
        if ($similarMatch['match'] !== null) {
            $similarWarning = "يوجد صنف مشابه في الدليل: *{$similarMatch['match']->name}* — تأكد أنه ليس نفس الصنف قبل التأكيد.";
        }

        // 2. مطابقة التصنيف (بدون إنشاء تصنيف عشوائي لحماية الشجرة)
        $category      = null;
        $categoryHints = [];
        if ($categoryQuery !== '') {
            $category = $this->findCategory($categoryQuery);
            if (!$category) {
                $categoryHints = Category::query()
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->limit(5)
                    ->pluck('name')
                    ->all();
            }
        }

        // 3. مطابقة الوحدة الأساسية
        $unit = $this->resolveUnit($unitQuery);
        if (!$unit) {
            return '⚠️ لا توجد أي وحدة مسجلة في النظام (شاشة الوحدات). يرجى إضافة وحدة أولاً.';
        }

        $profitMargin = ($cost > 0 && $sellingPrice > 0)
            ? round((($sellingPrice - $cost) / $cost) * 100, 2)
            : 0.0;

        $warnings = [];
        if ($similarWarning !== null) {
            $warnings[] = $similarWarning;
        }
        if ($categoryQuery !== '' && $category === null) {
            $hintsText  = !empty($categoryHints) ? ' (الأقرب/المتاح: ' . implode('، ', $categoryHints) . ')' : '';
            $warnings[] = "لم نجد تصنيفاً باسم \"{$categoryQuery}\"{$hintsText}؛ سيُحفظ بدون تصنيف إن أكدت الآن، أو أرسل `تصنيف [الاسم]`.";
        }
        if ($cost > 0 && $sellingPrice > 0 && $sellingPrice < $cost) {
            $warnings[] = 'سعر البيع أقل من التكلفة! يرجى المراجعة قبل التفعيل.';
        }

        $canActivateImmediately = Gate::forUser($user)->allows('item.update')
            && $category !== null
            && $sellingPrice > 0
            && ($cost <= 0 || $sellingPrice >= $cost);

        $itemDraft = [
            'name'           => mb_substr($name, 0, 250),
            'item_type'      => $itemType,
            'category_id'    => $category?->id,
            'category_path'  => $category?->path,
            'category_label' => $category?->name,
            'base_unit_id'   => $unit->id,
            'unit_label'     => $unit->name,
            'cost'           => $cost,
            'selling_price'  => $sellingPrice,
            'profit_margin'  => max(0.0, $profitMargin),
            'barcode'        => $barcode,
            'expiry_date'    => $expiryDate,
            'can_activate'   => $canActivateImmediately,
            'input_source'   => $inputSource,
        ];

        if ($senderPhone !== '') {
            $this->pendingActions->put($senderPhone, [
                'stage'  => 'confirm_item_draft',
                'intent' => 'create_item_draft',
                'data'   => $itemDraft,
            ]);

            return $this->formatPreviewMessage($itemDraft, $warnings, $currency);
        }

        return $this->persistConfirmedItem($user, $itemDraft, false);
    }

    /**
     * حفظ الصنف الجديد فعلياً عبر ItemService داخل Transaction آمنة.
     *
     * @param  array<string, mixed>  $draft
     */
    protected function persistConfirmedItem(User $user, array $draft, bool $activateImmediately): string
    {
        $canActivate = $activateImmediately
            && !empty($draft['can_activate'])
            && Gate::forUser($user)->allows('item.update');

        $unitRow = [
            'unit_id'           => (int) $draft['base_unit_id'],
            'conversion_factor' => 1,
            'cost'              => (float) ($draft['cost'] ?? 0),
            'price'             => (float) ($draft['selling_price'] ?? 0),
            'prices'            => [],
        ];

        if (!empty($draft['barcode'])) {
            $unitRow['barcodes'] = [(string) $draft['barcode']];
        }

        $payload = [
            'name'          => (string) $draft['name'],
            'item_type'     => (string) ($draft['item_type'] ?? 'product'),
            'profit_margin' => (float) ($draft['profit_margin'] ?? 0),
            'category_id'   => $draft['category_id'] ?? null,
            'category_path' => $draft['category_path'] ?? null,
            'base_unit_id'  => (int) $draft['base_unit_id'],
            'is_active'     => $canActivate,
            'is_composite'  => false,
            'track_batches' => true,
            'expiry_date'   => $draft['expiry_date'] ?? null,
            'units'         => [$unitRow],
        ];

        try {
            $item = $this->itemService->create($payload);
            $currency = (string) config('app.currency', 'SDG');
            $statusLabel = $item->is_active
                ? '✅ مفعّل وجاهز للبيع'
                : '📝 مسودة (غير مفعّل — بانتظار مراجعة وتفعيل المدير)';

            $out = "📦 *تم إضافة الصنف الجديد بنجاح*\n";
            $out .= "-----------------------------------\n";
            $out .= "🏷️ *الاسم*: {$item->name}\n";
            $out .= '📂 *التصنيف*: ' . ($item->category?->name ?? 'غير محدد') . "\n";
            $out .= '📏 *الوحدة*: ' . ($item->baseUnit?->name ?? '-') . "\n";
            if (!empty($draft['barcode'])) {
                $out .= "🔢 *الباركود*: `{$draft['barcode']}`\n";
            }
            $out .= '💰 *التكلفة*: ' . number_format((float) ($draft['cost'] ?? 0), 0) . " {$currency}\n";
            $out .= '💵 *سعر البيع*: ' . number_format((float) ($draft['selling_price'] ?? 0), 0) . " {$currency}\n";
            $out .= "📌 *الحالة*: {$statusLabel}";

            return trim($out);
        } catch (Throwable $e) {
            Log::error('❌ [WA-CreateItem] فشل إضافة الصنف عبر الواتساب', [
                'user_id' => $user->id,
                'name'    => $draft['name'] ?? null,
                'error'   => $e->getMessage(),
            ]);

            return '⚠️ تعذر حفظ الصنف الجديد حالياً: ' . $e->getMessage();
        }
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<int, string>  $warnings
     */
    protected function formatPreviewMessage(array $draft, array $warnings, string $currency): string
    {
        $sourceLabel = match ($draft['input_source'] ?? 'text') {
            'image' => 'من الصورة',
            'audio' => 'من الرسالة الصوتية',
            default => '',
        };

        $cost  = (float) ($draft['cost'] ?? 0);
        $price = (float) ($draft['selling_price'] ?? 0);

        $out = "🆕 *معاينة صنف جديد قبل الإضافة" . ($sourceLabel !== '' ? " {$sourceLabel}" : '') . "*\n";
        $out .= "-----------------------------------\n";
        $out .= "🏷️ *الاسم*: {$draft['name']}\n";
        $out .= '📂 *التصنيف*: ' . ($draft['category_label'] ?? 'غير محدد') . "\n";
        $out .= "📏 *الوحدة الأساسية*: {$draft['unit_label']}\n";
        if (!empty($draft['barcode'])) {
            $out .= "🔢 *الباركود*: `{$draft['barcode']}`\n";
        }
        if (!empty($draft['expiry_date'])) {
            $out .= "📅 *الصلاحية*: {$draft['expiry_date']}\n";
        }
        $out .= '💰 *التكلفة*: ' . ($cost > 0 ? number_format($cost, 0) . " {$currency}" : 'غير محددة (0)') . "\n";
        $out .= '💵 *سعر البيع*: ' . ($price > 0 ? number_format($price, 0) . " {$currency}" : 'غير محدد (0)') . "\n";
        if ($cost > 0 && $price > 0) {
            $out .= "📊 *هامش الربح*: {$draft['profit_margin']}%\n";
        }

        if (!empty($warnings)) {
            $out .= "\n🚨 *تنبيهات*:\n• " . implode("\n• ", $warnings) . "\n";
        }

        $out .= "\n-----------------------------------";
        $out .= "\n🏷️ لتغيير التصنيف أرسل: `تصنيف [الاسم]`";
        $out .= "\n✅ للحفظ كمسودة (غير مفعّل) أرسل: *تأكيد*";
        if (!empty($draft['can_activate'])) {
            $out .= "\n⚡ للحفظ والتفعيل الفوري أرسل: *تأكيد وتفعيل*";
        }
        $out .= "\n❎ للتراجع أرسل: *إلغاء* _(صالح لمدة 5 دقائق)_";

        return trim($out);
    }

    protected function findCategory(string $search): ?Category
    {
        $normalized = $this->normalizeArabic($search);

        return Category::query()
            ->where('is_active', true)
            ->where(function ($q) use ($search, $normalized) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhereRaw(
                        "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                        ["%{$normalized}%"]
                    );
            })
            ->orderByRaw('CASE WHEN name = ? THEN 1 WHEN name LIKE ? THEN 2 ELSE 3 END', [$search, "{$search}%"])
            ->first();
    }

    protected function resolveUnit(string $search): ?Unit
    {
        if ($search !== '') {
            $normalized = $this->normalizeArabic($search);
            $matched    = Unit::query()
                ->where(function ($q) use ($search, $normalized) {
                    $q->where('name', 'like', "%{$search}%")
                        ->orWhereRaw(
                            "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                            ["%{$normalized}%"]
                        );
                })
                ->first();

            if ($matched) {
                return $matched;
            }
        }

        return Unit::query()->orderBy('id')->first();
    }

    protected function cleanBarcode(mixed $raw): ?string
    {
        if (!is_scalar($raw)) {
            return null;
        }

        $digits = trim((string) preg_replace('/[^0-9A-Za-z\-]/', '', (string) $raw));

        return strlen($digits) >= 4 ? $digits : null;
    }

    protected function parseDate(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($raw))->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    protected function normalizeArabic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ٱ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }
}
