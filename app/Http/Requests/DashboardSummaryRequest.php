<?php

namespace App\Http\Requests;

use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;

class DashboardSummaryRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Period of the KPIs: the last N days, today included (#32).
            'days' => 'sometimes|nullable|integer|min:1|max:365',
            // Items per list in the pending block.
            'limit' => 'sometimes|nullable|integer|min:1|max:20',
        ];
    }
}
