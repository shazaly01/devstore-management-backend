<?php

namespace App\Http\Resources\Api\RepPortal;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * صنف في كتالوج المندوب (يُبنى وصفه في RepSaleDraftService::describeItem):
 * السعر الخاص بالعميل لكل وحدة والرصيد القابل للبيع في مخزن المندوب، بدون أي تكلفة أو هامش.
 *
 * @property-read array<string, mixed> $resource
 */
class RepItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $item = (array) $this->resource;

        return [
            'id'              => (int) $item['id'],
            'name'            => (string) $item['name'],
            'category_name'   => $item['category_name'] ?? null,
            'tracks_stock'    => (bool) $item['tracks_stock'],
            'sellable_stock'  => $item['sellable_stock'],
            'stock_label'     => $item['stock_label'] ?? null,
            'nearest_expiry'  => $item['nearest_expiry'] ?? null,
            'default_unit_id' => $item['default_unit_id'] ?? null,
            'units'           => $item['units'],
        ];
    }
}
