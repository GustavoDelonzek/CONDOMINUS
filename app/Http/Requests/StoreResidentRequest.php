<?php

namespace App\Http\Requests;

use App\Enums\MembershipRelationship;
use App\Http\Enums\EnumRoleUser;
use App\Http\Services\ResidentService;
use App\Tenancy\TenantContext;
use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A resident or porter registered by the syndic (#15). The phone is
 * normalized to E.164 by the service; the unit must be of the condominium.
 */
class StoreResidentRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $resident = $this->input('role', EnumRoleUser::RESIDENT->value) === EnumRoleUser::RESIDENT->value;

        return [
            'full_name' => 'required|string|max:255',
            'phone' => 'required|string|max:30',
            'role' => ['sometimes', 'string', Rule::in(ResidentService::ROLES)],
            // A resident lives in a unit; a porter has none.
            'unit_id' => $resident
                ? ['bail', 'required', 'uuid', $this->unitOfCondominium()]
                : ['prohibited'],
            'relationship' => $resident
                ? ['sometimes', 'nullable', 'string', Rule::enum(MembershipRelationship::class)]
                : ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return ResidentService::VALIDATION_MESSAGES;
    }

    protected function unitOfCondominium(): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists('units', 'id')
            ->where('condominium_id', app(TenantContext::class)->condominiumId())
            ->whereNull('deleted_at');
    }
}
