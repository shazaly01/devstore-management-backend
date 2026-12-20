<?php

namespace App\Http\Resources\Api\Pricing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BulkRepricingPreviewResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'item_id'                    => (int) $this['item_id'],
            'item_name'                  => (string) $this['item_name'],
            'category_id'                => (int) $this['category_id'],
            'category_name'              => (string) $this['category_name'],
            'item_unit_id'               => (int) $this['item_unit_id'],
            'unit_name'                  => (string) $this['unit_name'],
            'conversion_factor'          => isset($this['conversion_factor']) ? (float) $this['conversion_factor'] : 1.0,
            'current_price'              => (float) $this['current_price'],
            'current_cost'               => (float) $this['current_cost'],
            'expected_cost'              => isset($this['expected_cost']) ? (float) $this['expected_cost'] : (float) $this['current_cost'],
            'reference_foreign_cost'     => isset($this['reference_foreign_cost']) ? (float) $this['reference_foreign_cost'] : null,
            'purchase_currency_id'       => isset($this['purchase_currency_id']) ? (int) $this['purchase_currency_id'] : null,
            'foreign_currency_code'      => isset($this['foreign_currency_code']) ? (string) $this['foreign_currency_code'] : null,
            'profit_margin'              => isset($this['profit_margin']) ? (float) $this['profit_margin'] : 0.0,
            'item_profit_margin'         => isset($this['item_profit_margin']) ? (float) $this['item_profit_margin'] : 0.0,
            'min_margin_percentage'      => isset($this['min_margin_percentage']) ? (float) $this['min_margin_percentage'] : 0.0,
            'suggested_price'            => (float) $this['suggested_price'],
            'current_margin_percentage'  => (float) $this['current_margin_percentage'],
            'expected_margin_percentage' => (float) $this['expected_margin_percentage'],
            'is_negative_margin'         => (bool) ($this['is_negative_margin'] ?? false),
            'is_below_min_margin'        => (bool) ($this['is_below_min_margin'] ?? false),
            'price_changed'              => (bool) ($this['price_changed'] ?? (abs((float) $this['suggested_price'] - (float) $this['current_price']) > 0.009)),
            'cost_changed'               => (bool) ($this['cost_changed'] ?? false),
            'pricing_policy'             => (string) ($this['pricing_policy'] ?? 'manual'),
            'rounding_rule'              => (string) ($this['rounding_rule'] ?? 'none'),
            'item_rounding_rule'         => (string) ($this['item_rounding_rule'] ?? 'none'),
        ];
    }
}