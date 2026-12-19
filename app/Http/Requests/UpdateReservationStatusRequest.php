<?php

namespace App\Http\Requests;

use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;

class UpdateReservationStatusRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => 'required|string|in:confirmed,denied,canceled,completed',
            // Shown to the resident (#16). Required to deny (#42).
            'reason' => 'required_if:status,denied|nullable|string|max:1000',
            // The resident is told by default (#16); false opts out for this change.
            'notify_resident' => 'sometimes|boolean',
        ];
    }
}
