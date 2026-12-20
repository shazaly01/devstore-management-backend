<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AccountResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $journalLinesCount = (int) ($this->journal_lines_count ?? 0);

        if ($this->relationLoaded('childrenRecursive')) {
            $hasChildren = $this->childrenRecursive->isNotEmpty();
            $childrenResource = AccountResource::collection($this->childrenRecursive);
        } elseif ($this->relationLoaded('children')) {
            $hasChildren = $this->children->isNotEmpty();
            $childrenResource = AccountResource::collection($this->children);
        } else {
            $hasChildren = (int) ($this->children_count ?? 0) > 0;
            $childrenResource = AccountResource::collection($this->whenLoaded('children'));
        }

        $isSystem = $this->isProtectedSystemAccount();
        $isControl = $this->isControlAccount();

        $user = $request->user();
        $hideGlobalBalances = $user && (
            $user->scopedCostCenterId() !== null
            || $user->scopedStoreId() !== null
            || $user->scopedTreasuryId() !== null
            || $user->scopedBankId() !== null
        );

        return [
            'id'                   => $this->id,
            'name'                 => $this->name,
            'code'                 => $this->code,
            'type'                 => $this->type,
            'nature'               => $this->nature ?? 'debit',
            'is_system'            => $isSystem,
            'is_control'           => $isControl,
            'requires_cost_center' => (bool) $this->requires_cost_center,
            'opening_balance'      => $hideGlobalBalances ? null : (float) $this->opening_balance,
            'current_balance'      => $hideGlobalBalances ? null : (float) $this->current_balance,
            'parent_id'            => $this->parent_id,
            'has_children'         => $hasChildren,
            'journal_lines_count'  => $journalLinesCount,
            'can_add_children'     => !$isControl && $journalLinesCount === 0,
            'can_edit'             => !$isSystem && !$hasChildren && $journalLinesCount === 0,
            'can_delete'           => !$isSystem && !$hasChildren && $journalLinesCount === 0,

            // شحن الحسابات الأبناء بشكل شجري تلقائي في حال تم استدعاؤهم بالـ Eager Loading
            'children'             => $childrenResource,

            // شحن الحساب الأب
            'parent'               => new AccountResource($this->whenLoaded('parent')),

            'created_at'           => $this->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
