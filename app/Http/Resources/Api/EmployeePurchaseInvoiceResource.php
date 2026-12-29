<?php

namespace App\Http\Resources\Api;

use App\Models\SaleItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * فاتورة من مشتريات الموظف: الأصناف والمبالغ فقط.
 * قائمة مسموح بها عمداً: لا عمولات ولا خزينة ولا ملاحظات داخلية، لأن الموظف نفسه يطّلع عليها.
 */
class EmployeePurchaseInvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => (int) $this->id,
            'invoice_number'  => (string) $this->invoice_number,
            'invoice_type'    => (string) $this->invoice_type,
            'invoice_date'    => $this->invoice_date?->format('Y-m-d'),
            'subtotal'        => round((float) $this->subtotal, 2),
            'discount_amount' => round((float) $this->discount_amount, 2),
            'tax_amount'      => round((float) $this->tax_amount, 2),
            'grand_total'     => round((float) $this->grand_total, 2),
            'items'           => $this->items->map(fn (SaleItem $line) => [
                'id'         => (int) $line->id,
                'item_name'  => (string) ($line->item?->name ?? ''),
                'unit_name'  => (string) ($line->itemUnit?->unit?->name ?? ''),
                'quantity'   => round((float) $line->quantity, 4),
                'unit_price' => round((float) $line->unit_price, 2),
                'line_total' => round((float) $line->grand_total, 2),
            ])->values(),
        ];
    }
}
