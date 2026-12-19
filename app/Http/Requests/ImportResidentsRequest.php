<?php

namespace App\Http\Requests;

use App\Services\Residents\ResidentImporter;
use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The CSV of the resident import (#15), sent the same way to the preview
 * and to the commit.
 */
class ImportResidentsRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:'.ResidentImporter::MAX_KILOBYTES],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'Envie o arquivo CSV.',
            'file.mimes' => 'O arquivo precisa ser CSV.',
            'file.max' => 'O arquivo pode ter no máximo '.ResidentImporter::MAX_KILOBYTES.' KB.',
        ];
    }
}
