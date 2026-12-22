<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PayrollRunResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'period'           => $this->period,
            'period_label'     => $this->period_label,
            'run_date'         => $this->run_date ? $this->run_date->format('Y-m-d') : null,
            'total_amount'     => round((float) $this->total_amount, 2),
            'journal_entry_id' => $this->journal_entry_id,
            'entry_number'     => $this->whenLoaded('journalEntry', fn () => $this->journalEntry?->entry_number),
            'user_name'        => $this->whenLoaded('user', fn () => $this->user?->full_name),
            'notes'            => $this->notes,
            'total_purchases_deduction' => $this->whenLoaded('lines', fn () => round((float) $this->lines->sum('purchases_deduction'), 2)),
            'lines_count'      => $this->whenCounted('lines'),
            'lines'            => $this->whenLoaded('lines', function () {
                return $this->lines->map(fn ($line) => [
                    'id'               => $line->id,
                    'employee_id'      => $line->employee_id,
                    'employee_name'    => $line->employee?->name,
                    'cost_center_id'   => $line->cost_center_id,
                    'cost_center_name' => $line->costCenter?->name,
                    'amount'           => round((float) $line->amount, 2),
                    'purchases_deduction' => round((float) $line->purchases_deduction, 2),
                    'net_amount'       => round((float) $line->amount - (float) $line->purchases_deduction, 2),
                ])->values();
            }),
            'created_at'       => $this->created_at ? $this->created_at->toISOString() : null,
        ];
    }
}
