<?php

namespace App\Services\Reservations;

/**
 * The booking rules of a common area (#41), read from the booking_rules
 * JSON with defaults. Reservations are made in fixed periods ("slots"),
 * as condominium rules usually set them ("Noite 18:00–23:00"); an area
 * without slots has one, "Dia inteiro", from opening to closing time.
 *
 * Empty values (the panel sends null for a cleared field) take the
 * default. max_duration_hours and fee are only shown in the panel: the
 * length of a reservation comes from its slot.
 */
final class BookingRules
{
    public const WHOLE_DAY = 'Dia inteiro';

    /** Opening hours of the whole-day slot when the area sets none. */
    public const DEFAULT_OPENS_AT = '08:00';

    public const DEFAULT_CLOSES_AT = '22:00';

    public const DEFAULT_MIN_ADVANCE_HOURS = 24;

    public const DEFAULT_MAX_ADVANCE_DAYS = 60;

    /** A confirmed reservation can be canceled by the resident until this many hours before it starts (#42). */
    public const DEFAULT_CANCEL_UNTIL_HOURS = 48;

    /**
     * @param  list<array{label: string, start: string, end: string}>  $slots  times as HH:MM, in the condominium's zone
     * @param  ?int  $maxPerUnitPerMonth  null: no limit
     */
    public function __construct(
        public readonly array $slots,
        public readonly int $minAdvanceHours,
        public readonly int $maxAdvanceDays,
        public readonly ?int $maxPerUnitPerMonth,
        public readonly bool $requiresApproval,
        public readonly int $cancelUntilHours = self::DEFAULT_CANCEL_UNTIL_HOURS,
    ) {}

    public static function from(?array $rules): self
    {
        $rules ??= [];
        $value = fn (string $key) => ($rules[$key] ?? null) === '' ? null : ($rules[$key] ?? null);

        $slots = collect($value('slots') ?? [])
            ->filter(fn ($slot) => is_array($slot) && ! empty($slot['start']) && ! empty($slot['end']))
            ->map(fn (array $slot) => [
                'label' => trim((string) ($slot['label'] ?? '')) ?: "{$slot['start']}–{$slot['end']}",
                'start' => (string) $slot['start'],
                'end' => (string) $slot['end'],
            ])
            ->sortBy('start')
            ->values()
            ->all();

        if ($slots === []) {
            $slots = [[
                'label' => self::WHOLE_DAY,
                'start' => $value('opens_at') ?? self::DEFAULT_OPENS_AT,
                'end' => $value('closes_at') ?? self::DEFAULT_CLOSES_AT,
            ]];
        }

        $perMonth = $value('max_reservations_per_unit_per_month');

        return new self(
            slots: $slots,
            minAdvanceHours: (int) ($value('min_advance_hours') ?? self::DEFAULT_MIN_ADVANCE_HOURS),
            maxAdvanceDays: (int) ($value('max_advance_days') ?? self::DEFAULT_MAX_ADVANCE_DAYS),
            maxPerUnitPerMonth: $perMonth === null ? null : (int) $perMonth,
            requiresApproval: (bool) ($value('requires_approval') ?? false),
            cancelUntilHours: (int) ($value('cancel_until_hours') ?? self::DEFAULT_CANCEL_UNTIL_HOURS),
        );
    }
}
