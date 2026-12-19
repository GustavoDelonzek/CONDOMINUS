<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReservationResource extends JsonResource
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
            'number' => $this->number,
            'protocol' => $this->protocol,
            'condominium_id' => $this->condominium_id,
            'common_area_id' => $this->common_area_id,
            'common_area' => $this->whenLoaded('commonArea', fn () => [
                'id' => $this->commonArea->id,
                'name' => $this->commonArea->name,
                'capacity' => $this->commonArea->capacity,
                'booking_rules' => $this->commonArea->booking_rules,
            ]),
            'unit_id' => $this->unit_id,
            // Null for a block of the area (status blocked, #42).
            'unit' => $this->whenLoaded('unit', fn () => $this->unit ? [
                'id' => $this->unit->id,
                'number' => $this->unit->number,
                'floor' => $this->unit->floor,
            ] : null),
            'user_id' => $this->user_id,
            'user' => $this->whenLoaded('user', fn () => $this->user ? [
                'id' => $this->user->id,
                'full_name' => $this->user->full_name,
                'phone_number' => $this->user->phone_number,
            ] : null),
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'status' => $this->status,
            'notes' => $this->notes,
            // Decision of the syndic (#42); for a block, its reason.
            'decided_at' => $this->decided_at,
            'decided_by' => $this->decided_by,
            'decision_reason' => $this->decision_reason,
            'canceled_at' => $this->canceled_at,
            'canceled_by' => $this->canceled_by,
            'cancel_reason' => $this->cancel_reason,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
