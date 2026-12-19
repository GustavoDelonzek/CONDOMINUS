<?php

namespace App\Bot;

/**
 * Texts repeated across handlers.
 */
final class Messages
{
    public const MENU_OPTIONS = ['Registrar Ocorrência', 'Fazer Reserva', 'Meus Pedidos', 'Falar com o Síndico'];

    /** Words that also pick each menu option. */
    public const MENU_ALIASES = [
        0 => ['ocorrencia', 'registrar'],
        1 => ['reserva', 'reservar'],
        2 => ['pedidos', 'meus pedidos', 'protocolo', 'consultar', 'acompanhar'],
        3 => ['atendente', 'sindico'],
    ];

    public const MENU = "*Bot Condominus*\nOlá! Como posso te ajudar hoje?\n\n1 - Registrar Ocorrência\n2 - Fazer Reserva\n3 - Meus Pedidos\n4 - Falar com o Síndico\n\n_A qualquer momento: *voltar* volta um passo, *menu* cancela e volta ao início, *síndico* deixa uma mensagem para o síndico._";

    public const ANYTHING_ELSE = 'Posso te ajudar com mais alguma coisa? (Sim/Não)';

    public const UNKNOWN_NUMBER = 'Olá! Não encontramos o seu número em nosso sistema. Entre em contato com a administração.';

    public const CANCELLED = 'Tudo bem, cancelei. Nada foi registrado.';

    public const ONE_PHOTO_ONLY = "Só consigo guardar 1 foto por ocorrência. Para trocar a foto, digite *voltar*.\nResponda *1* para confirmar ou *2* para cancelar.";

    public const MEDIA_NOT_UNDERSTOOD = 'Ainda não entendo áudios, figurinhas, vídeos ou arquivos. Por favor, responda por texto.';

    public static function noMembership(string $name): string
    {
        return "Olá, {$name}! Você não tem nenhum vínculo ativo neste condomínio. Entre em contato com o síndico.";
    }
}
