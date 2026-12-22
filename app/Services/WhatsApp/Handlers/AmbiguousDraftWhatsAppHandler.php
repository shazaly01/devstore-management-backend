<?php

namespace App\Services\WhatsApp\Handlers;

use App\Models\Customer;
use App\Models\Supplier;
use App\Models\User;
use App\Services\WhatsApp\Contracts\QueryHandlerInterface;
use App\Services\WhatsApp\PendingActionStoreService;
use App\Services\WhatsApp\WhatsAppDraftItemsPreviewService;
use App\Services\WhatsApp\WhatsAppDraftSessionService;
use App\Services\WhatsApp\WhatsAppMessageFormatter;
use App\Services\WhatsApp\WhatsAppUserResolverService;

class AmbiguousDraftWhatsAppHandler implements QueryHandlerInterface
{
    public function __construct(
        protected SaleDraftWhatsAppHandler $saleHandler,
        protected PurchaseDraftWhatsAppHandler $purchaseHandler,
        protected WhatsAppUserResolverService $userResolver,
        protected PendingActionStoreService $pendingActions,
        protected ?WhatsAppDraftSessionService $draftSessions = null,
        protected ?WhatsAppMessageFormatter $fmt = null
    ) {
        $this->draftSessions = $draftSessions ?? app(WhatsAppDraftSessionService::class);
        $this->fmt           = $fmt ?? app(WhatsAppMessageFormatter::class);
    }

    public function getIntentName(): string
    {
        return 'create_draft_ambiguous';
    }

    public function getDescription(): string
    {
        return 'توجيه ذكي للمسودات الغامضة بين مبيعات ومشتريات حسب الصلاحيات وبيانات العميل/المورد.';
    }

    public function handle(array $parsedIntent): string
    {
        /** @var User|null $user */
        $user = $parsedIntent['user'] ?? null;
        if (!$user) {
            return '⛔ لإنشاء مسودات الفواتير عبر الواتساب، يجب أولاً ربط رقم هاتفك بحساب مستخدم داخل النظام.';
        }

        $canSale     = $this->userResolver->canHandleIntent($user, 'create_sale_draft');
        $canPurchase = $this->userResolver->canHandleIntent($user, 'create_purchase_draft');

        if (!$canSale && !$canPurchase) {
            return '⛔ حسابك لا يملك صلاحية إنشاء مسودات مبيعات أو مشتريات عبر الواتساب.';
        }

        // لا نسأل المستخدم سؤالاً لا يملك صلاحيته
        if ($canSale && !$canPurchase) {
            $parsedIntent['intent'] = 'create_sale_draft';
            return $this->saleHandler->handle($parsedIntent);
        }

        if ($canPurchase && !$canSale) {
            $parsedIntent['intent'] = 'create_purchase_draft';
            return $this->purchaseHandler->handle($parsedIntent);
        }

        $partySearch = trim((string) (
            $parsedIntent['party_name']
            ?? $parsedIntent['customer_name']
            ?? $parsedIntent['supplier_name']
            ?? ''
        ));
        $rawItems    = is_array($parsedIntent['items'] ?? null) ? $parsedIntent['items'] : [];
        $senderPhone = trim((string) ($parsedIntent['sender_phone'] ?? ''));

        if ($partySearch !== '') {
            $matchesCustomer = $this->existsInTable(Customer::class, $partySearch);
            $matchesSupplier = $this->existsInTable(Supplier::class, $partySearch);

            if ($matchesCustomer && !$matchesSupplier) {
                $parsedIntent['intent']                 = 'create_sale_draft';
                $parsedIntent['customer_name']          = $partySearch;
                $parsedIntent['_requires_confirmation'] = true;

                return $this->saleHandler->handle($parsedIntent);
            }

            if ($matchesSupplier && !$matchesCustomer) {
                $parsedIntent['intent']                 = 'create_purchase_draft';
                $parsedIntent['supplier_name']          = $partySearch;
                $parsedIntent['_requires_confirmation'] = true;

                return $this->purchaseHandler->handle($parsedIntent);
            }
        }

        $rawItems = array_values($rawItems);

        if (empty($rawItems)) {
            return "⚠️ ما لقيت أصناف واضحة عشان أعمل المسودة.\n"
                . 'رسّل مثلاً: ' . $this->fmt->code('فاتورة مبيعات لـ [عميل]: ...') . ' أو ' . $this->fmt->code('فاتورة مشتريات من [مورد]: ...');
        }

        if ($senderPhone !== '') {
            $this->pendingActions->put($senderPhone, [
                'stage'  => 'awaiting_invoice_type',
                'intent' => 'create_draft_ambiguous',
                'data'   => [
                    'items'         => $rawItems,
                    'party_name'    => $partySearch !== '' ? $partySearch : null,
                    'payment_type'  => $parsedIntent['payment_type'] ?? null,
                    'currency_code' => $parsedIntent['currency_code'] ?? null,
                    'input_source'  => (string) ($parsedIntent['_input_source'] ?? 'document'),
                    'transcript'    => $parsedIntent['transcript'] ?? null,
                ],
            ]);
            $this->draftSessions->put($senderPhone, [
                'invoice_type'  => null,
                'party_id'      => null,
                'party_name'    => $partySearch !== '' ? $partySearch : null,
                'payment_type'  => $parsedIntent['payment_type'] ?? null,
                'currency_code' => $parsedIntent['currency_code'] ?? null,
                'input_source'  => (string) ($parsedIntent['_input_source'] ?? 'document'),
                'transcript'    => $parsedIntent['transcript'] ?? null,
                'items'         => $rawItems,
            ]);
        }

        // قائمة الأصناف بنفس ترقيم أوامر التصحيح، بدون أسعار لأن نوع الفاتورة (بيع أم تكلفة) لم يُحدد بعد
        $preview = app(WhatsAppDraftItemsPreviewService::class);
        $result  = $preview->renderInitialList($rawItems, null, 'ما لقيته في الأصناف، بدّله أو احذفه');

        $headerLines = [$this->fmt->header('🧾', "مسودة جديدة · {$result['count']} صنف")];
        if ($partySearch !== '') {
            $headerLines[] = "الاسم الظاهر: {$partySearch}";
        }

        return $this->fmt->card([
            implode("\n", $headerLines),
            $result['list'],
            $this->fmt->heavyDivider(),
            "❓ الفاتورة دي *مبيعات* لعميل ولا *مشتريات* من مورد؟\n"
                . 'رسّل النوع والاسم سوا، مثلاً: ' . $this->fmt->code('مبيعات صيدلية الأمل كاش') . ' أو ' . $this->fmt->code('مشتريات شركة النيل آجل') . "\n"
                . 'أو رسّل ' . $this->fmt->code('1') . ' للمبيعات · ' . $this->fmt->code('2') . ' للمشتريات',
            $preview->editHint(),
        ]);
    }

    /**
     * @param  class-string<Customer|Supplier>  $modelClass
     */
    protected function existsInTable(string $modelClass, string $search): bool
    {
        $normalized = $this->normalizeArabic($search);

        return $modelClass::query()
            ->where(function ($q) use ($search, $normalized) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhereRaw(
                        "LOWER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(name, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه')) LIKE ?",
                        ["%{$normalized}%"]
                    );
            })
            ->exists();
    }

    protected function normalizeArabic(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');

        return str_replace(['أ', 'إ', 'آ', 'ى', 'ة'], ['ا', 'ا', 'ا', 'ي', 'ه'], $text);
    }
}
