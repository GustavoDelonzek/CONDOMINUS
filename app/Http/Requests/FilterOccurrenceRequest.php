<?php

namespace App\Http\Requests;

use App\Enums\OccurrenceCategory;
use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FilterOccurrenceRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => 'sometimes|string|in:open,in_progress,resolved,closed',
            'category' => ['sometimes', 'string', Rule::enum(OccurrenceCategory::class)],
            'priority' => 'sometimes|string|in:low,medium,high',
            'unit_id' => 'sometimes|uuid',
            // Days in the condominium's time zone, both inclusive (#53).
            'date_from' => 'sometimes|date_format:Y-m-d',
            'date_to' => 'sometimes|date_format:Y-m-d|after_or_equal:date_from',
            // Protocol ("OC-42", "42") or text in the title/description.
            'search' => 'sometimes|nullable|string|max:100',
            // Age: newest first (default) or oldest first.
            'sort' => 'sometimes|string|in:newest,oldest',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ];
    }
}
