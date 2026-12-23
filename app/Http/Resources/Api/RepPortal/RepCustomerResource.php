<?php

namespace App\Http\Resources\Api\RepPortal;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * بيانات العميل كما يراها المندوب على الجوال (بدون أي حقول محاسبية داخلية)
 */
class RepCustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $balance = round((float) ($this->current_balance ?? 0), 2);
        $creditLimit = round((float) ($this->credit_limit ?? 0), 2);
        $overdueAmount = array_key_exists('overdue_amount', $this->resource->getAttributes())
            ? round((float) ($this->overdue_amount ?? 0), 2)
            : null;

        return [
            'id'              => (int) $this->id,
            'name'            => (string) $this->name,
            'phone'           => $this->phone,
            'current_balance' => $balance,
            'credit_limit'    => $creditLimit,
            // المتاح من سقف الائتمان (null عند عدم تحديد سقف للعميل)
            'available_credit' => $creditLimit > 0 ? round($creditLimit - $balance, 2) : null,
            'overdue_amount'  => $overdueAmount,
            'last_sale_at'    => $this->last_sale_at ? Carbon::parse($this->last_sale_at)->format('Y-m-d') : null,
            'price_list_name' => $this->whenLoaded('priceList', fn () => $this->priceList?->name),
            // مجموع التحصيلات بانتظار تأكيد المحاسب (في بطاقة العميل فقط، null في القوائم)
            'pending_receipts_amount' => array_key_exists('pending_receipts_amount', $this->resource->getAttributes())
                ? round((float) $this->pending_receipts_amount, 2)
                : null,
        ];
    }
}
