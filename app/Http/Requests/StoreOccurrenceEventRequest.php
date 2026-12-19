<?php

namespace App\Http\Requests;

use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Public reply or internal note written in the panel (#39). Other event
 * types are recorded by the system, never posted.
 */
class StoreOccurrenceEventRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => 'required|string|in:public_reply,internal_note',
            'body' => 'required|string|max:5000',
            'notify_resident' => 'sometimes|boolean',
        ];
    }
}
