<?php

namespace App\Http\Requests;

use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;

class FilterReservationRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => 'sometimes|string|in:pending,confirmed,canceled,completed,denied',
            'common_area_id' => 'sometimes|string|exists:common_areas,id',
            // Days of the reservation in the condominium's time zone, both inclusive (#53).
            'date_from' => 'sometimes|date_format:Y-m-d',
            'date_to' => 'sometimes|date_format:Y-m-d|after_or_equal:date_from',
            // Protocol ("RS-17", "17") or unit number.
            'search' => 'sometimes|nullable|string|max:100',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ];
    }
}
