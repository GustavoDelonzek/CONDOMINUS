<?php

namespace App\Http\Requests;

use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Days of GET /common-areas/{id}/availability (#41), in the condominium's
 * time zone, both inclusive. Defaults and the longest range: see
 * CommonAreaService::availability().
 */
class CommonAreaAvailabilityRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'from' => 'sometimes|nullable|date_format:Y-m-d',
            'to' => array_filter([
                'sometimes', 'nullable', 'date_format:Y-m-d',
                $this->filled('from') ? 'after_or_equal:from' : null,
            ]),
        ];
    }
}
