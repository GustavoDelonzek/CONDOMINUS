<?php

namespace App\Bot\Handlers;

use App\Bot\BotContext;
use App\Bot\BotFlow;
use App\Bot\BotState;
use App\Bot\Input;
use App\Bot\Messages;
use App\Bot\Options;
use App\Bot\Transition;
use App\Models\BotConversation;
use App\Models\CommonArea;

class MenuHandler implements StateHandler
{
    public function __construct(private readonly MyRequestsHandler $myRequests) {}

    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        if ($conversation->isPorter()) {
            return $this->porter($conversation, $input, $context);
        }

        return match (Options::pick($input, Messages::MENU_OPTIONS, Messages::MENU_ALIASES)) {
            0 => $this->occurrence($conversation),
            1 => $this->reservation($conversation),
            2 => $this->myRequests->open($conversation, $context),
            3 => self::syndicMessage($conversation),
            default => Transition::reply('Opção inválida. Responda com o número de 1 a 4.', Messages::MENU)->invalid(),
        };
    }

    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        return null;
    }

    /**
     * The porter's menu (#90): occurrence, "Meus pedidos" and "Falar com o
     * síndico", numbered 1 to 3. Asking for a reservation by name gets a
     * short answer instead of "opção inválida".
     */
    private function porter(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        return match (Options::pick($input, Messages::PORTER_MENU_OPTIONS, Messages::PORTER_MENU_ALIASES)) {
            0 => self::startOccurrence(),
            1 => $this->myRequests->open($conversation, $context),
            2 => self::syndicMessage($conversation),
            default => in_array($input->normalized(), [...Messages::MENU_ALIASES[1], 'fazer reserva'], true)
                ? Transition::reply(Messages::RESERVATION_RESIDENTS_ONLY, Messages::PORTER_MENU)
                : Transition::reply('Opção inválida. Responda com o número de 1 a 3.', Messages::PORTER_MENU)->invalid(),
        };
    }

    /**
     * The list of areas to book, numbered. Also used by "voltar" from the
     * date step.
     *
     * @param  list<string>  $areaIds
     */
    public static function areaList(array $areaIds): string
    {
        $names = CommonArea::whereIn('id', $areaIds)->pluck('name', 'id');

        return Options::render(
            "*Nova Reserva*\nSelecione a área desejada:",
            array_map(fn ($id) => $names[$id] ?? '—', $areaIds),
        );
    }

    /**
     * Start "Falar com o síndico" (#12) in a conversation with no task yet:
     * from the menu, or with the global command.
     */
    public static function syndicMessage(BotConversation $conversation): Transition
    {
        // A porter has no unit and may write too (#90).
        if (! $conversation->unit_id && ! $conversation->isPorter()) {
            return self::syndicMessageResidentsOnly();
        }

        return Transition::reply(SyndicMessageHandler::PROMPT)
            ->to(BotState::SYNDIC_MESSAGE, [])
            ->flow(BotFlow::HANDOFF);
    }

    private function occurrence(BotConversation $conversation): Transition
    {
        if (! $conversation->unit_id) {
            return self::residentsOnly('ocorrências');
        }

        return self::startOccurrence();
    }

    private static function startOccurrence(): Transition
    {
        return Transition::reply(OccurrenceHandler::categoryPrompt())
            ->to(BotState::OCCURRENCE_CATEGORY)
            ->flow(BotFlow::OCCURRENCE);
    }

    private function reservation(BotConversation $conversation): Transition
    {
        if (! $conversation->unit_id) {
            return self::residentsOnly('reservas');
        }

        $areas = CommonArea::where('condominium_id', $conversation->condominium_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        if ($areas->isEmpty()) {
            return Transition::reply('Não há áreas comuns disponíveis para reserva neste condomínio.', Messages::MENU);
        }

        $areaIds = $areas->pluck('id')->all();

        return Transition::reply(self::areaList($areaIds))
            ->to(BotState::RESERVATION_AREA, ['available_areas' => $areaIds])
            ->flow(BotFlow::RESERVATION);
    }

    public static function residentsOnly(string $what): Transition
    {
        return Transition::reply(
            "Essa opção é exclusiva para moradores vinculados a uma unidade. Como síndico, use o painel administrativo para gerenciar {$what}.",
            Messages::MENU,
        );
    }

    /** "Falar com o síndico" without a unit and not a porter (a syndic): not about the panel. */
    public static function syndicMessageResidentsOnly(): Transition
    {
        return Transition::reply(
            'Falar com o síndico está disponível só para moradores vinculados a uma unidade.',
            Messages::MENU,
        );
    }
}
