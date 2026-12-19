<?php

namespace App\Bot;

/**
 * Texts repeated across handlers.
 */
final class Messages
{
    public const MENU = "*Bot Condominus*\nOlá! Como posso te ajudar hoje?\n\n1 - Registrar Ocorrência\n2 - Fazer Reserva\n3 - Consultar Protocolo\n4 - Falar com Atendente\n\n_Digite 0 para cancelar a qualquer momento._";

    public const ANYTHING_ELSE = 'Posso te ajudar com mais alguma coisa? (Sim/Não)';

    public const UNKNOWN_NUMBER = 'Olá! Não encontramos o seu número em nosso sistema. Entre em contato com a administração.';

    public static function noMembership(string $name): string
    {
        return "Olá, {$name}! Você não tem nenhum vínculo ativo neste condomínio. Entre em contato com o síndico.";
    }
}
