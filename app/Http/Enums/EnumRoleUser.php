<?php

namespace App\Http\Enums;

/**
 * Roles of a membership in a condominium.
 *
 * PORTER (#90): uses only the WhatsApp bot, with no unit. In the bot: register
 * an occurrence of the entrance or a common area (shown as "Portaria" where
 * a resident's shows the unit, and told to the syndic like any other), "Meus
 * pedidos" with their own occurrences, and "Falar com o síndico". No
 * reservations (the menu hides them; asking gets "A reserva é feita pelos
 * moradores") and no panel (403 on its routes, like residents). Someone who
 * is resident and porter in the same condominium talks to the bot as the
 * resident of the unit.
 */
enum EnumRoleUser: string
{
    case SUPER_ADMIN = 'super_admin';
    case COMPANY_ADMIN = 'company_admin';
    case SYNDIC = 'syndic';
    case PORTER = 'porter';
    case LANDLORD = 'landlord';
    case RESIDENT = 'resident';
}
