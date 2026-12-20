<?php

namespace App\Http\Resources;

use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MessageLogResource extends JsonResource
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
            'direction' => $this->direction,
            'status' => $this->status,
            'error' => $this->error,
            'content' => $this->content,
            'media_url' => $this->media_url,
            // Masked (#6): the full number is only in the resident's detail.
            'phone_masked' => Phone::mask($this->phone_number),
            'user' => $this->whenLoaded('user', fn () => [
                'id' => $this->user->id,
                // The name this condominium gave, never another's (#80).
                'full_name' => $this->user->displayNameIn($this->condominium_id),
            ]),
            'created_at' => $this->created_at,
        ];
    }
}
