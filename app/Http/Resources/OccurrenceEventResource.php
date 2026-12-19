<?php

namespace App\Http\Resources;

use App\Enums\OccurrenceEventType;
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
            'payload' => (object) $this->safePayload(),
            'created_at' => $this->created_at,
        ];
    }

    /**
     * Since #70 a notification_failed keeps only its code; rows recorded
     * before still carry payload.error (an exception's text). The timeline
     * is append-only, so it is left out here instead of rewritten.
     *
     * @return array<string, mixed>
     */
    private function safePayload(): array
    {
        $payload = $this->payload ?? [];

        if ($this->type === OccurrenceEventType::NOTIFICATION_FAILED) {
            unset($payload['error']);
        }

        return $payload;
    }
}
