<?php

namespace App\Services\Reservations;

use Carbon\CarbonImmutable;

/**
 * One period of a common area on one day, in the condominium's zone. A
 * slot whose end is not after its start ends on the next day
 * ("18:00–02:00").
 */
final class Slot
{
    public function __construct(
        public readonly string $label,
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
    ) {}

    /** "Noite (18:00–23:00)", for the resident. */
    public function describe(): string
    {
        $hours = $this->start->format('H:i').'–'.$this->end->format('H:i');

        return $this->label === $hours ? $hours : "{$this->label} ({$hours})";
    }

    /** @return array{label: string, start_time: string, end_time: string} */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'start_time' => $this->start->toIso8601String(),
            'end_time' => $this->end->toIso8601String(),
        ];
    }
}
