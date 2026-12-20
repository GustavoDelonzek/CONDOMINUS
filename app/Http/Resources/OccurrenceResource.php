<?php

namespace App\Http\Resources;

use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OccurrenceResource extends JsonResource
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
            // Fixed list (#40): the value for filters, the label to show.
            'category' => $this->category->value,
            'category_label' => $this->category->label(),
            'title' => $this->title,
            'channel' => $this->channel,
            'description' => $this->description,
            'status' => $this->status,
            'priority' => $this->priority,
            // Statuses the panel may move to; the rule lives in OccurrenceStatus (#39).
            'allowed_transitions' => array_map(
                fn ($status) => $status->value,
                $this->resource->statusEnum()->allowedTransitions(),
            ),
            // Those of allowed_transitions that need close_reason (#74).
            'transitions_requiring_reason' => array_map(
                fn ($status) => $status->value,
                $this->resource->statusEnum()->transitionsRequiringReason(),
            ),
            // Last public reply, kept for the current inbox; the history is
            // in GET /occurrences/{id}/events (#39).
            'admin_response' => $this->admin_response,
            'responded_at' => $this->responded_at,
            'first_response_at' => $this->first_response_at,
            'resolved_at' => $this->resolved_at,
            'closed_at' => $this->closed_at,
            // Rating of the service, asked by the bot on resolving (#29).
            // resolution_confirmed: the answer to "foi resolvido?" (false: reopened).
            'rating_requested_at' => $this->rating_requested_at,
            'resolution_confirmed' => $this->resolution_confirmed,
            'rating' => $this->rating,
            'rating_comment' => $this->rating_comment,
            'rated_at' => $this->rated_at,
            'unit_id' => $this->unit_id,
            // Where it comes from, ready to show: "Bloco A - 101", or
            // "Portaria" for a porter's occurrence, which has no unit (#90).
            'location_label' => $this->when(
                $this->resource->relationLoaded('unit'),
                fn () => $this->resource->locationLabel(),
            ),
            // Null for a porter's occurrence (#90).
            'unit' => $this->whenLoaded('unit', fn () => [
                'id' => $this->unit->id,
                'number' => $this->unit->number,
                'floor' => $this->unit->floor,
                'block' => $this->unit->relationLoaded('block') && $this->unit->block ? [
                    'id' => $this->unit->block->id,
                    'name' => $this->unit->block->name,
                ] : null,
            ]),
            'user_id' => $this->user_id,
            'user' => $this->whenLoaded('user', fn () => [
                'id' => $this->user->id,
                // The name this condominium gave, never another's (#80).
                'full_name' => $this->user->displayNameIn($this->condominium_id, $this->unit_id),
                // Masked (#6): the full number is only in the resident's detail.
                'phone_masked' => Phone::mask($this->user->phone_number),
                'email' => $this->user->email,
            ]),
            'occurrence_media' => $this->whenLoaded('occurrenceMedias', fn () => $this->occurrenceMedias->map(fn ($media) => [
                'id' => $media->id,
                // Authenticated route (JWT and X-Condo-Id), not a public URL (#11).
                'media_url' => route('occurrences.media', ['occurrence' => $this->id, 'media' => $media->id]),
                'media_type' => $media->media_type,
                'mime_type' => $media->mime_type,
                'uploaded_at' => $media->uploaded_at,
            ])),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
