<?php

namespace App\Http\Requests;

use App\Tenancy\TenantContext;
use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * A reservation made by the syndic in the panel (#31), for a unit of the
 * condominium. Start and end are those of a period of the area, as GET
 * /common-areas/{id}/availability returns them.
 */
class StoreReservationRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $condominiumId = app(TenantContext::class)->condominiumId();
        // Raw input in a query on a uuid column fails in Postgres: a unit_id
        // that is not a UUID gets an id that matches no membership.
        $unitId = $this->input('unit_id');
        $unitId = is_string($unitId) && Str::isUuid($unitId) ? $unitId : '00000000-0000-0000-0000-000000000000';

        return [
            'common_area_id' => [
                'bail', 'required', 'uuid',
                Rule::exists('common_areas', 'id')->where('condominium_id', $condominiumId)->whereNull('deleted_at'),
            ],
            'unit_id' => [
                'bail', 'required', 'uuid',
                Rule::exists('units', 'id')->where('condominium_id', $condominiumId)->whereNull('deleted_at'),
            ],
            // The resident who asked; when missing, a resident of the unit.
            'user_id' => [
                'bail', 'sometimes', 'nullable', 'uuid',
                Rule::exists('memberships', 'user_id')
                    ->where('condominium_id', $condominiumId)
                    ->where('unit_id', $unitId)
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
            // ISO 8601; without an offset, the condominium's time zone.
            'start_time' => 'required|date',
            'end_time' => 'required|date|after:start_time',
            'notes' => 'sometimes|nullable|string|max:1000',
        ];
    }
}
