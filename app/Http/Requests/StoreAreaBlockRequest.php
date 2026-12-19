<?php

namespace App\Http\Requests;

use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The syndic blocks a common area for a period (#42). Free times, not
 * bound to the area's periods; ISO 8601, without an offset in the
 * condominium's time zone. Whether it ends in the future is checked by
 * ReservationService::block(), after reading it in that time zone.
 */
class StoreAreaBlockRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'start_time' => 'required|date',
            'end_time' => 'required|date|after:start_time',
            'reason' => 'sometimes|nullable|string|max:1000',
        ];
    }
}
