<?php

namespace App\Http\Requests;

use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;

class DashboardActivityRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Rows of the feed (FRONTEND#61).
            'limit' => 'sometimes|nullable|integer|min:1|max:20',
        ];
    }
}
