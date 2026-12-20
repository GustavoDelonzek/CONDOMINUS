<?php

namespace App\Enums;

/**
 * Why the syndic closed an occurrence without going through the work
 * (#74): a short fixed list, "other" with a text. Required by
 * OccurrenceStatus::requiresReasonTo().
 */
enum OccurrenceCloseReason: string
{
    case DUPLICATE = 'duplicate';
    case UNFOUNDED = 'unfounded';
    case RESOLVED_ELSEWHERE = 'resolved_elsewhere';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::DUPLICATE => 'Duplicada',
            self::UNFOUNDED => 'Improcedente',
            self::RESOLVED_ELSEWHERE => 'Resolvida por outro canal',
            self::OTHER => 'Outro',
        };
    }

    /** "other" says nothing by itself: the syndic writes the reason. */
    public function requiresNote(): bool
    {
        return $this === self::OTHER;
    }

    /**
     * The list for the panel, in this order.
     *
     * @return list<array{value: string, label: string, requires_note: bool}>
     */
    public static function options(): array
    {
        return array_map(fn (self $reason) => [
            'value' => $reason->value,
            'label' => $reason->label(),
            'requires_note' => $reason->requiresNote(),
        ], self::cases());
    }
}
