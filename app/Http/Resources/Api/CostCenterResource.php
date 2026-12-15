<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CostCenterResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'parent_id'      => $this->parent_id,
            'code'           => $this->code,
            'name'           => $this->name,
            'description'    => $this->description,
            'is_active'      => (bool) $this->is_active,
            'children_count' => $this->whenCounted('children'),
            'parent'         => $this->whenLoaded('parent', fn () => $this->parent ? [
                'id'   => $this->parent->id,
                'code' => $this->parent->code,
                'name' => $this->parent->name,
            ] : null),
            'children'       => $this->when(
                $this->relationLoaded('childrenRecursive') || $this->relationLoaded('children'),
                fn () => CostCenterResource::collection(
                    $this->relationLoaded('childrenRecursive') ? $this->childrenRecursive : $this->children
                )
            ),
            'created_at'     => $this->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
