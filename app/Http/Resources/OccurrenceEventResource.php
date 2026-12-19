<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One entry of the occurrence timeline (#39).
 */
class OccurrenceEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'occurrence_id' => $this->occurrence_id,
            'type' => $this->type->value,
            'visibility' => $this->type->isInternal() ? 'internal' : 'public',
            'actor_type' => $this->actor_type->value,
            'actor' => $this->whenLoaded('actor', fn () => $this->actor ? [
                'id' => $this->actor->id,
                'full_name' => $this->actor->full_name,
            ] : null),
            'body' => $this->body,
            'payload' => (object) ($this->payload ?? []),
            'created_at' => $this->created_at,
        ];
    }
}
