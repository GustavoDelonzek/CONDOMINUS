<?php

namespace App\Http\Requests;

use App\Http\Services\SearchService;
use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SearchRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Name, phone, unit ("B 402"), protocol ("OC-12") or text (FRONTEND#62).
            'q' => 'present|nullable|string|max:100',
            // One group only, or every group (the default).
            'scope' => ['sometimes', 'nullable', 'string', Rule::in(['all', ...SearchService::SCOPES])],
        ];
    }
}
