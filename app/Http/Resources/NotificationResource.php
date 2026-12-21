<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A notification of the panel's bell (FRONTEND#58). kind and subject say
 * what happened and what the action opens; title and body are the text
 * written when it happened.
 *
 * @mixin \Illuminate\Notifications\DatabaseNotification
 */
class NotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = (array) $this->data;

        return [
            'id' => $this->id,
            'kind' => $data['kind'] ?? $this->type,
            'title' => $data['title'] ?? '',
            'body' => $data['body'] ?? '',
            'subject' => $data['subject'] ?? null,
            'extra' => $data['extra'] ?? null,
            'read_at' => $this->read_at?->toJSON(),
            'created_at' => $this->created_at?->toJSON(),
        ];
    }
}
