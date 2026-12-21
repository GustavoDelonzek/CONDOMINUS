<?php

namespace App\Http\Requests;

use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;

class FilterNotificationRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Only the unread ones (the bell's "Não lidas" tab).
            'unread' => 'sometimes|boolean',
            'per_page' => 'sometimes|integer|min:1|max:50',
        ];
    }
}
