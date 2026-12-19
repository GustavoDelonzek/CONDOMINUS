<?php

namespace App\Http\Requests;

use App\Enums\MembershipRelationship;
use App\Http\Services\ResidentService;
use Illuminate\Validation\Rule;

/**
 * Partial edit of a resident (#15). Whether the unit is required depends on
 * the final role, so that check is in ResidentService.
 */
class UpdateResidentRequest extends StoreResidentRequest
{
    public function rules(): array
    {
        return [
            'full_name' => 'sometimes|string|max:255',
            'phone' => 'sometimes|string|max:30',
            'role' => ['sometimes', 'string', Rule::in(ResidentService::ROLES)],
            'unit_id' => ['bail', 'sometimes', 'nullable', 'uuid', $this->unitOfCondominium()],
            'relationship' => ['sometimes', 'nullable', 'string', Rule::enum(MembershipRelationship::class)],
            'status' => 'sometimes|string|in:active,inactive',
        ];
    }
}
