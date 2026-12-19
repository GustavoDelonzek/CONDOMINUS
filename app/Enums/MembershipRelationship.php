<?php

namespace App\Enums;

use Illuminate\Support\Str;

/**
 * How a resident is linked to the unit (#15). Only for residents; the
 * syndic and the porter have no unit.
 */
enum MembershipRelationship: string
{
    case OWNER = 'owner';
    case TENANT = 'tenant';
    case DEPENDENT = 'dependent';

    public function label(): string
    {
        return match ($this) {
            self::OWNER => 'Proprietário',
            self::TENANT => 'Inquilino',
            self::DEPENDENT => 'Dependente',
        };
    }

    /**
     * The value of a spreadsheet cell: the API value or the Portuguese word,
     * any case, with or without accents ("Proprietário", "inquilino").
     */
    public static function fromSpreadsheet(string $value): ?self
    {
        $value = Str::lower(Str::ascii(trim($value)));

        return match ($value) {
            'owner', 'proprietario', 'proprietaria', 'dono', 'dona' => self::OWNER,
            'tenant', 'inquilino', 'inquilina', 'locatario', 'locataria' => self::TENANT,
            'dependent', 'dependente' => self::DEPENDENT,
            default => null,
        };
    }
}
