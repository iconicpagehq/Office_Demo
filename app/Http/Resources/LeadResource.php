<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeadResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'company' => $this->company,
            'source' => $this->source,
            'lead_sheet_id' => $this->lead_sheet_id ? (int) $this->lead_sheet_id : null,
            'sheet' => $this->whenLoaded('sheet', function () {
                return $this->sheet ? [
                    'id' => $this->sheet->id,
                    'name' => $this->sheet->name,
                    'category' => $this->sheet->category,
                    'color' => $this->sheet->color,
                ] : null;
            }),
            'status' => $this->status,
            'department_id' => $this->department_id,
            'department' => $this->whenLoaded('department', function () {
                return [
                    'id' => $this->department->id,
                    'name' => $this->department->name
                ];
            }),
            'created_by' => $this->created_by,
            'creator' => $this->whenLoaded('creator', function () {
                return [
                    'id' => $this->creator->id,
                    'name' => $this->creator->name
                ];
            }),
            'assigned_to' => $this->assigned_to,
            'assigned_user' => $this->whenLoaded('assignedUser', function () {
                return $this->assignedUser ? [
                    'id' => $this->assignedUser->id,
                    'name' => $this->assignedUser->name,
                    'designation' => $this->assignedUser->designation,
                ] : null;
            }),
            'extra_fields' => $this->formatted_extra_fields,
            'notes_count' => $this->notes_count ?? 0,
            'calls_count' => (int) ($this->calls_count ?? 0),
            'call_outcomes' => $this->call_outcomes ?? [],
            'pending_followups_count' => $this->pending_followups_count,
            'overdue_followups_count' => $this->overdue_followups_count,
            'next_followup' => $this->whenLoaded('pendingFollowups', function () {
                $next = $this->pendingFollowups->first();
                if (! $next) {
                    return null;
                }

                return [
                    'id' => $next->id,
                    'followup_date' => $next->followup_date?->toIso8601String(),
                    'followup_type' => $next->followup_type,
                    'agenda' => $next->agenda,
                    'is_overdue' => $next->followup_date ? $next->followup_date->isPast() : false,
                ];
            }),
            'deleted_at' => $this->deleted_at,
            'status_logs' => $this->whenLoaded('statusLogs'),
            'converted_to_customer_id' => $this->converted_to_customer_id,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'notes' => $this->whenLoaded('notes'), // Assuming NoteResource if needed, but array for now
            'followups' => $this->whenLoaded('followups'),
            'activities' => $this->whenLoaded('activities'),
        ];
    }
}
