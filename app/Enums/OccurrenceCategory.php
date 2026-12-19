<?php

namespace App\Enums;

/**
 * Subject of an occurrence (#40): a fixed list, separate from the channel
 * it came through. Categories per condominium are future work.
 */
enum OccurrenceCategory: string
{
    case MAINTENANCE = 'maintenance';
    case CLEANING = 'cleaning';
    case NOISE = 'noise';
    case SECURITY = 'security';
    case LEAK = 'leak';
    case COMMON_AREAS = 'common_areas';
    /** "Falar com o síndico" in the bot (#12): not offered in the list. */
    case SERVICE = 'service';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::MAINTENANCE => 'Manutenção',
            self::CLEANING => 'Limpeza',
            self::NOISE => 'Barulho',
            self::SECURITY => 'Segurança',
            self::LEAK => 'Vazamento',
            self::COMMON_AREAS => 'Áreas comuns',
            self::SERVICE => 'Atendimento',
            self::OTHER => 'Outros',
        };
    }

    /**
     * Priority an occurrence starts with; the syndic may change it.
     */
    public function defaultPriority(): string
    {
        return match ($this) {
            self::LEAK, self::SECURITY => 'high',
            default => 'medium',
        };
    }

    /**
     * The categories a resident picks from in the bot, in this order.
     *
     * @return list<self>
     */
    public static function forResidents(): array
    {
        return array_values(array_filter(self::cases(), fn (self $category) => $category !== self::SERVICE));
    }
}
