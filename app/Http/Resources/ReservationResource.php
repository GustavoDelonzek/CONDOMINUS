<?php

namespace App\Http\Resources;

use App\Enums\MessageStatus;
use App\Services\Reservations\ReservationNotifier;
use App\Support\Phone;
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
                // The name this condominium gave, never another's (#80).
                'full_name' => $this->user->displayNameIn($this->condominium_id, $this->unit_id),
                // Masked (#6): the full number is only in the resident's detail.
                'phone_masked' => Phone::mask($this->user->phone_number),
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
            // The last notice to the resident (#16), null when none was
            // recorded. Only a code for the failure: the provider's error
            // stays in message_logs, never shown (#70).
            'resident_notification' => $this->whenLoaded('latestNotification', fn () => $this->latestNotification ? [
                'status' => $this->latestNotification->status->value,
                'reason' => match (true) {
                    $this->latestNotification->status !== MessageStatus::FAILED => null,
                    $this->latestNotification->error === ReservationNotifier::NO_INSTANCE_ERROR => 'no_instance',
                    default => 'send_failed',
                },
                'created_at' => $this->latestNotification->created_at,
                'updated_at' => $this->latestNotification->updated_at,
            ] : null),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
