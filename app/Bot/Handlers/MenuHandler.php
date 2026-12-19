<?php

namespace App\Bot\Handlers;

use App\Bot\BotContext;
use App\Bot\BotFlow;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Bot\Input;
use App\Bot\Messages;
use App\Bot\Transition;
use App\Models\BotConversation;
use App\Models\CommonArea;

class MenuHandler implements StateHandler
{
    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        return match ($input->text) {
            '1' => $this->occurrence($conversation),
            '2' => $this->reservation($conversation),
            '3' => Transition::reply("*Consultar Protocolo*\nInforme o protocolo (exemplo: OC-42 ou RS-17):")
                ->to(BotState::PROTOCOL_QUERY)
                ->flow(BotFlow::PROTOCOL),
            '4' => Transition::reply("*Atendimento Humano*\nEstou pausando o bot e avisando nossa equipe. Alguém vai falar com você em breve!")
                ->flow(BotFlow::HANDOFF)
                ->end(ConversationOutcome::HANDOFF),
            default => Transition::reply("Opção inválida. Escolha de 1 a 4 ou digite 'sair'.", Messages::MENU)->invalid(),
        };
    }

    private function occurrence(BotConversation $conversation): Transition
    {
        if (! $conversation->unit_id) {
            return $this->residentsOnly('ocorrências');
        }

        return Transition::reply("*Nova Ocorrência*\nDigite um título curto para o seu registro:")
            ->to(BotState::OCCURRENCE_TITLE)
            ->flow(BotFlow::OCCURRENCE);
    }

    private function reservation(BotConversation $conversation): Transition
    {
        if (! $conversation->unit_id) {
            return $this->residentsOnly('reservas');
        }

        $areas = CommonArea::where('condominium_id', $conversation->condominium_id)
            ->where('is_active', true)
            ->get();

        if ($areas->isEmpty()) {
            return Transition::reply('Não há áreas comuns disponíveis para reserva neste condomínio.', Messages::MENU);
        }

        $menu = "*Nova Reserva*\nSelecione a área desejada:\n";
        foreach ($areas as $index => $area) {
            $menu .= ($index + 1)." - {$area->name}\n";
        }

        return Transition::reply($menu)
            ->to(BotState::RESERVATION_AREA, ['available_areas' => $areas->pluck('id')->all()])
            ->flow(BotFlow::RESERVATION);
    }

    private function residentsOnly(string $what): Transition
    {
        return Transition::reply(
            "Essa opção é exclusiva para moradores vinculados a uma unidade. Como síndico, use o painel administrativo para gerenciar {$what}.",
            Messages::MENU,
        );
    }
}
