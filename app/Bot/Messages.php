<?php

namespace App\Bot;

/**
 * Texts repeated across handlers.
 */
final class Messages
{
    public const MENU_OPTIONS = ['Registrar Ocorrência', 'Fazer Reserva', 'Consultar Protocolo', 'Falar com Atendente'];

    /** Words that also pick each menu option. */
    public const MENU_ALIASES = [
        0 => ['ocorrencia', 'registrar'],
        1 => ['reserva', 'reservar'],
        2 => ['protocolo', 'consultar'],
        3 => ['atendente'],
    ];

    public const MENU = "*Bot Condominus*\nOlá! Como posso te ajudar hoje?\n\n1 - Registrar Ocorrência\n2 - Fazer Reserva\n3 - Consultar Protocolo\n4 - Falar com Atendente\n\n_A qualquer momento: *voltar* volta um passo, *menu* cancela e volta ao início, *atendente* chama uma pessoa._";

    public const ANYTHING_ELSE = 'Posso te ajudar com mais alguma coisa? (Sim/Não)';

    public const UNKNOWN_NUMBER = 'Olá! Não encontramos o seu número em nosso sistema. Entre em contato com a administração.';

    public const CANCELLED = 'Tudo bem, cancelei. Nada foi registrado.';

    public const HANDOFF = "*Atendimento Humano*\nEstou pausando o bot e avisando nossa equipe. Alguém vai falar com você em breve!";

    public const MEDIA_NOT_UNDERSTOOD = 'Ainda não entendo áudios, figurinhas, vídeos ou arquivos. Por favor, responda por texto.';

    public static function noMembership(string $name): string
    {
        return "Olá, {$name}! Você não tem nenhum vínculo ativo neste condomínio. Entre em contato com o síndico.";
    }
}
