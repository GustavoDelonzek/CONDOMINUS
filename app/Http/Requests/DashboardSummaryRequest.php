<?php

namespace App\Http\Requests;

use App\Http\Services\DashboardService;
use App\Traits\HasCondominiumContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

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
            // Or a chosen period (FRONTEND#61): days in the condominium's
            // time zone, both inclusive, as the report reads them. Both or
            // neither; they take the place of `days`.
            'from' => 'nullable|date_format:Y-m-d|required_with:to',
            'to' => array_filter([
                'nullable',
                'date_format:Y-m-d',
                'required_with:from',
                $this->filled('from') ? 'after_or_equal:from' : null,
            ]),
        ];
    }

    /**
     * The longest chosen period is DashboardService::MAX_DAYS, as the report.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty() || ! $this->filled('from') || ! $this->filled('to')) {
                    return;
                }

                $from = CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->input('from'));
                $to = CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->input('to'));

                if ($from !== null && $to !== null && $from->diffInDays($to) + 1 > DashboardService::MAX_DAYS) {
                    $validator->errors()->add('from', 'O período pode ter no máximo '.DashboardService::MAX_DAYS.' dias.');
                }
            },
        ];
    }
}
