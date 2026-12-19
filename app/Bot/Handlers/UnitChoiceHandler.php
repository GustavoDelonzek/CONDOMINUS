<?php

namespace App\Bot\Handlers;

use App\Bot\BotContext;
use App\Bot\BotState;
use App\Bot\Input;
use App\Bot\Messages;
use App\Bot\Options;
use App\Bot\Transition;
use App\Models\BotConversation;
use App\Models\Unit;

/**
 * A resident with more than one unit in the condominium says which one
 * the conversation is about (#13), before the menu.
 */
class UnitChoiceHandler implements StateHandler
{
    /**
     * @param  list<string>  $unitIds
     */
    public static function question(array $unitIds): string
    {
        return Options::render('Você tem mais de uma unidade neste condomínio. Sobre qual delas é o atendimento?', self::labels($unitIds));
    }

    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        $unitIds = $conversation->data['units'] ?? [];
        $index = Options::pick($input, self::labels($unitIds));

        if ($index === null) {
            return Transition::reply('Opção inválida. Responda com o número da unidade.', self::question($unitIds))->invalid();
        }

        return Transition::reply(Messages::MENU)
            ->forUnit($unitIds[$index])
            ->to(BotState::MENU, []);
    }

    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        return Transition::reply(self::question($conversation->data['units'] ?? []));
    }

    /**
     * "Bloco A - 101", or "Unidade 101" without a block.
     *
     * @param  list<string>  $unitIds
     * @return list<string>
     */
    private static function labels(array $unitIds): array
    {
        $units = Unit::with('block')->whereIn('id', $unitIds)->get()->keyBy('id');

        return array_map(function ($id) use ($units) {
            $unit = $units[$id] ?? null;
            if (! $unit) {
                return '—';
            }

            return $unit->block ? "{$unit->block->name} - {$unit->number}" : "Unidade {$unit->number}";
        }, $unitIds);
    }
}
