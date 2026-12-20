<?php

namespace App\Http\Resources;

use App\Enums\MembershipRelationship;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A resident or porter (a membership) for the panel (#15). The phone is
 * masked by default; the full number goes only in the detail and in the
 * answers to an edit, where the syndic needs it (withFullPhone()).
 *
 * @mixin \App\Models\Membership
 */
class ResidentResource extends JsonResource
{
    private bool $fullPhone = false;

    public function withFullPhone(): static
    {
        $this->fullPhone = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $relationship = $this->relationship ? MembershipRelationship::tryFrom($this->relationship) : null;

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            // The name this condominium gave; never the one of another (#15).
            'full_name' => $this->whenLoaded('user', fn () => $this->resource->displayName()),
            'phone_masked' => $this->whenLoaded('user', fn () => Phone::mask($this->user?->phone_number)),
            'phone_number' => $this->when($this->fullPhone && $this->relationLoaded('user'), fn () => $this->user?->phone_number),
            'role' => $this->role,
            'relationship' => $this->relationship,
            'relationship_label' => $relationship?->label(),
            'status' => $this->is_active ? 'active' : 'inactive',
            'starts_at' => $this->starts_at,
            'ends_at' => $this->ends_at,
            'unit_id' => $this->unit_id,
            'unit' => $this->whenLoaded('unit', fn () => $this->unit ? [
                'id' => $this->unit->id,
                'number' => $this->unit->number,
                'floor' => $this->unit->floor,
                'block' => $this->unit->relationLoaded('block') && $this->unit->block ? [
                    'id' => $this->unit->block->id,
                    'name' => $this->unit->block->name,
                ] : null,
            ] : null),
            // Bot onboarding (#44): "disputed" means the person who answered
            // said the unit is not theirs; saving the resident clears it.
            'onboarding' => [
                'status' => $this->resource->onboardingStatus(),
                'unit_confirmed_at' => $this->unit_confirmed_at,
                'unit_disputed_at' => $this->unit_disputed_at,
                'privacy_notice_ack_at' => $this->privacy_notice_ack_at,
                'privacy_notice_version' => $this->privacy_notice_version,
            ],
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
