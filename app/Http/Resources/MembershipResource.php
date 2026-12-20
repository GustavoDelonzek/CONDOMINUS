<?php

namespace App\Http\Resources;

use App\Http\Enums\EnumRoleUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MembershipResource extends JsonResource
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
            'role' => $this->role,
            'is_active' => $this->is_active,
            // Only a syndic is warned of new occurrences (#73).
            'notify_new_occurrences' => $this->when(
                $this->role === EnumRoleUser::SYNDIC->value,
                fn () => (bool) $this->notify_new_occurrences,
            ),
            'condominium' => $this->whenLoaded('condominium', fn () => [
                'id' => $this->condominium->id,
                'name' => $this->condominium->name,
            ]),
            'unit' => $this->whenLoaded('unit', fn () => $this->unit ? [
                'id' => $this->unit->id,
                'number' => $this->unit->number,
                'floor' => $this->unit->floor,
            ] : null),
        ];
    }
}
