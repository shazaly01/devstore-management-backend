<?php

namespace App\Http\Resources\Api;

use App\Models\FiscalYear;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FiscalYearResource extends JsonResource
{
    /**
     * تحويل بيانات السنة المالية إلى استجابة JSON موحدة
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'name'           => $this->name,
            'start_date'     => $this->start_date ? $this->start_date->format('Y-m-d') : null,
            'end_date'       => $this->end_date ? $this->end_date->format('Y-m-d') : null,
            'status'         => $this->status,
            'status_label'   => $this->status === FiscalYear::STATUS_OPEN ? 'مفتوحة' : 'مغلقة',
            'notes'          => $this->notes,
            'closed_at'                => $this->closed_at ? $this->closed_at->toDateTimeString() : null,
            'closed_by'                => $this->closed_by,
            'closed_by_name'           => $this->whenLoaded('closedByUser', fn () => $this->closedByUser?->full_name ?? $this->closedByUser?->name),
            'closing_journal_entry_id' => $this->closing_journal_entry_id,
            'closing_entry_number'     => $this->whenLoaded('closingJournalEntry', fn () => $this->closingJournalEntry?->entry_number),
            'entries_count'            => $this->whenCounted('journalEntries'),
            'created_at'     => $this->created_at ? $this->created_at->toDateTimeString() : null,
            'updated_at'     => $this->updated_at ? $this->updated_at->toDateTimeString() : null,
        ];
    }
}
