<?php

namespace App\Http\Requests;

use App\Enums\MembershipRelationship;
use App\Http\Services\ResidentService;
use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FilterResidentRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Filters are nullable: "?status=" means no filter, as in #53.
        return [
            // Name of the person, unit number or block name.
            'search' => 'sometimes|nullable|string|max:100',
            'status' => 'sometimes|nullable|string|in:active,inactive',
            'role' => ['sometimes', 'nullable', 'string', Rule::in(ResidentService::ROLES)],
            'relationship' => ['sometimes', 'nullable', 'string', Rule::enum(MembershipRelationship::class)],
            'block_id' => 'sometimes|nullable|uuid',
            'unit_id' => 'sometimes|nullable|uuid',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ];
    }
}
