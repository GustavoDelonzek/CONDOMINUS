<?php

namespace App\Http\Requests;

use App\Enums\OccurrenceCloseReason;
use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOccurrenceRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => 'required|string|in:open,in_progress,resolved,closed',
            'priority' => 'sometimes|string|in:low,medium,high',
            'admin_response' => 'sometimes|nullable|string',
            'notify_resident' => 'sometimes|boolean',
            // Required for a direct close (#74), as is the note for "other":
            // checked against the current status in OccurrenceService;
            // ignored on any other transition.
            'close_reason' => ['sometimes', 'nullable', Rule::enum(OccurrenceCloseReason::class)],
            'close_reason_note' => 'sometimes|nullable|string|max:500',
        ];
    }
}
