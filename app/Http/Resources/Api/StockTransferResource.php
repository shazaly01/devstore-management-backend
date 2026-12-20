<?php

namespace App\Http\Resources\Api;

use App\Services\StockTransferService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StockTransferResource extends JsonResource
{
    /**
     * تحويل مستند التحويل بين المخازن إلى بنية JSON متوافقة مع الواجهة الأمامية
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $scope = $request->attributes->get('_stock_transfer_user_scope');
        if ($scope === null) {
            $scope = app(StockTransferService::class)->resolveUserTransferScope($user);
            $request->attributes->set('_stock_transfer_user_scope', $scope);
        }

        $isUnscoped = (bool) ($scope['is_unscoped'] ?? true);
        $scopedStoreId = $scope['store_id'] ?? null;
        $scopedCcIds = $scope['cost_center_ids'] ?? [];

        if ($isUnscoped) {
            $isOutgoing = true;
            $isIncoming = true;
        } elseif ($scopedStoreId !== null) {
            $isOutgoing = (int) $this->from_store_id === (int) $scopedStoreId;
            $isIncoming = (int) $this->to_store_id === (int) $scopedStoreId;
        } else {
            $sourceCcId = $this->from_cost_center_id;
            $destCcId = $this->to_cost_center_id;
            $isOutgoing = $sourceCcId !== null && in_array((int) $sourceCcId, $scopedCcIds, true);
            $isIncoming = $destCcId !== null && in_array((int) $destCcId, $scopedCcIds, true);
        }

        $canConfirm = $user
            ? ($this->isDraft() && $user->can('confirm', $this->resource) && $isIncoming)
            : false;
        $canMutateByState = $isUnscoped || $this->isDraft();
        $canEdit = $user
            ? ($user->can('update', $this->resource) && $isOutgoing && $canMutateByState)
            : false;
        $canDelete = $user
            ? ($user->can('delete', $this->resource) && $isOutgoing && $canMutateByState)
            : false;

        return [
            'id'                    => $this->id,
            'transfer_number'       => $this->transfer_number,
            'transfer_date'         => $this->transfer_date ? Carbon::parse($this->transfer_date)->format('Y-m-d') : null,
            'status'                => $this->status,
            'status_label'          => $this->isDraft() ? 'مسودة' : 'مؤكد',

            'from_store_id'         => $this->from_store_id,
            'from_store_name'       => $this->whenLoaded('fromStore', fn () => $this->fromStore?->name),
            'to_store_id'           => $this->to_store_id,
            'to_store_name'         => $this->whenLoaded('toStore', fn () => $this->toStore?->name),

            'from_cost_center_id'   => $this->from_cost_center_id,
            'from_cost_center_name' => $this->whenLoaded('fromCostCenter', fn () => $this->fromCostCenter?->name),
            'to_cost_center_id'     => $this->to_cost_center_id,
            'to_cost_center_name'   => $this->whenLoaded('toCostCenter', fn () => $this->toCostCenter?->name),

            'total_cost'            => (float) $this->total_cost,
            'notes'                 => $this->notes,
            'items_count'           => $this->whenLoaded('items', fn () => $this->items->count(), $this->items_count ?? 0),

            'journal_entry_id'      => $this->journal_entry_id,
            'journal_entry_no'      => $this->whenLoaded('journalEntry', fn () => $this->journalEntry?->entry_number),

            'user_id'               => $this->user_id,
            'user_name'             => $this->whenLoaded('user', fn () => $this->user?->full_name ?? $this->user?->username),
            'confirmed_by'          => $this->confirmed_by,
            'confirmer_name'        => $this->whenLoaded('confirmer', fn () => $this->confirmer?->full_name ?? $this->confirmer?->username),
            'confirmed_at'          => $this->confirmed_at?->format('Y-m-d H:i:s'),

            'items'                 => StockTransferItemResource::collection($this->whenLoaded('items')),
            'is_incoming'           => $isIncoming,
            'is_outgoing'           => $isOutgoing,
            'can_confirm'           => $canConfirm,
            'can_edit'              => $canEdit,
            'can_delete'            => $canDelete,
            'created_at'            => $this->created_at?->format('Y-m-d H:i:s'),
            'updated_at'            => $this->updated_at?->format('Y-m-d H:i:s'),
        ];
    }
}
