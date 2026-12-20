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
        // Filters are nullable: a cleared filter sent as "?status=" reaches
        // here as null and means "no filter", not a 422 (#53).
        return [
            'status' => 'sometimes|nullable|string|in:pending,confirmed,canceled,completed,denied,expired,blocked',
            'common_area_id' => 'sometimes|nullable|string|exists:common_areas,id',
            // Days of the reservation in the condominium's time zone, both inclusive (#53).
            'date_from' => 'sometimes|nullable|date_format:Y-m-d',
            'date_to' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:date_from',
            // Reservations and blocks whose period touches these days, both
            // inclusive: a block that began the day before is kept (FRONT#16).
            'overlaps_from' => 'sometimes|nullable|date_format:Y-m-d',
            'overlaps_to' => 'sometimes|nullable|date_format:Y-m-d|after_or_equal:overlaps_from',
            // Protocol ("RS-17", "17") or unit number.
            'search' => 'sometimes|nullable|string|max:100',
            // By the date of the reservation: latest first (default) or
            // soonest first, so the pending queue starts with the nearest (#71).
            'sort' => 'sometimes|nullable|string|in:newest,oldest',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ];
    }
}
