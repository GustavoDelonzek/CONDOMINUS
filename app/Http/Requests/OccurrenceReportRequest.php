<?php

namespace App\Http\Requests;

use App\Traits\HasCondominiumContext;
use Illuminate\Foundation\Http\FormRequest;

class OccurrenceReportRequest extends FormRequest
{
    use HasCondominiumContext;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Days in the condominium's time zone, both inclusive (#32), as the
        // listings read date_from/date_to (#53). A missing "to" is today and
        // a missing "from" is 29 days before "to". The longest period is
        // checked by OccurrenceReportService.
        return [
            'from' => 'sometimes|nullable|date_format:Y-m-d',
            'to' => array_filter([
                'sometimes',
                'nullable',
                'date_format:Y-m-d',
                $this->filled('from') ? 'after_or_equal:from' : null,
            ]),
        ];
    }
}
