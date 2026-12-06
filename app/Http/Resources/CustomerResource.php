<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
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
            'industry' => $this->industry,
            'address' => $this->address,
            'status' => $this->status,
            'monthly_mrr' => round((float) ($this->monthly_mrr ?? 0), 2),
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
            'brands' => $this->brands_list,
            'designated_person' => $this->designated_person,
            'assigned_to' => $this->assigned_to,
            'assigned_user' => $this->whenLoaded('assignedPerson', function () {
                return $this->assignedPerson ? [
                    'id' => $this->assignedPerson->id,
                    'name' => $this->assignedPerson->name,
                    'designation' => $this->assignedPerson->designation,
                ] : null;
            }),
            'designated_display' => $this->designated_person
                ?: ($this->assignedPerson?->name ?? $this->creator?->name),
            'portal_enabled' => $this->portal_enabled,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
