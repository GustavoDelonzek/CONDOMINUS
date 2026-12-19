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

    /** No data at all: the number may have been typed wrong (#44). */
    public const UNKNOWN_NUMBER = 'Olá! Não encontrei seu número no cadastro deste condomínio. Peça ao síndico ou à administração para cadastrar você.';

    /** Known person, no active link here. No name: it may be another person (#44). */
    public const NO_MEMBERSHIP = 'Olá! Seu número não tem cadastro ativo neste condomínio. Fale com o síndico ou com a administração.';

    /** The person said the unit is not theirs (#44): nothing is shown until the syndic checks. */
    public const UNIT_DISPUTED = 'Olá! Seu cadastro está em revisão pelo síndico. Por segurança, não posso mostrar nenhum dado agora. Fale com o síndico ou com a administração.';

    public const CANCELLED = 'Tudo bem, cancelei. Nada foi registrado.';

    public const ONE_PHOTO_ONLY = "Só consigo guardar 1 foto por ocorrência. Para trocar a foto, digite *voltar*.\nResponda *1* para confirmar ou *2* para cancelar.";

    public const MEDIA_NOT_UNDERSTOOD = 'Ainda não entendo áudios, figurinhas, vídeos ou arquivos. Por favor, responda por texto.';
}
