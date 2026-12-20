<?php

namespace App\Bot\Handlers;

use App\Bot\BotContext;
use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Bot\Input;
use App\Bot\Messages;
use App\Bot\Options;
use App\Bot\Transition;
use App\Http\Services\ResidentService;
use App\Models\BotConversation;
use App\Models\Membership;
use Illuminate\Support\Collection;

/**
 * First contact of a registered number (#44), before the menu:
 *
 * 1. UNIT_CONFIRM: "Você é da unidade Bloco A - 304?". No name is used
 *    before "sim": the syndic may have typed the number wrong. "Não" marks
 *    the links as disputed, for the syndic to check in the panel, and ends
 *    the conversation without showing anything.
 * 2. PRIVACY_NOTICE: the short privacy notice (#6) with the policy link.
 *    The answer records acknowledgment (date and version), not consent:
 *    the legal basis is the condominium's administration. Until it is
 *    recorded, the notice comes again before the menu.
 *
 * The conversation data holds the ids of the links being onboarded
 * ("memberships") and the units for the unit question that may follow
 * ("units", see UnitChoiceHandler).
 */
class OnboardingHandler implements StateHandler
{
    private const YES_NO = ['Sim', 'Não'];

    private const YES_NO_ALIASES = [
        0 => ['s', 'sou', 'isso', 'confirmo'],
        1 => ['n', 'nao sou'],
    ];

    /** Answers that mean "ciente" to the notice. */
    private const ACKNOWLEDGE = ['1', 'ok', 'ciente', 'estou ciente', 'sim', 's', 'continuar', 'li'];

    private const ROLE_LABELS = [
        'syndic' => 'Síndico(a)',
        'company_admin' => 'Administração',
        'porter' => 'Portaria',
        'landlord' => 'Proprietário(a)',
        'resident' => 'Morador(a)',
    ];

    /**
     * Where a new conversation starts for these links, or null when the
     * onboarding is done and it goes to the unit question or the menu.
     *
     * @param  Collection<int, Membership>  $memberships
     */
    public static function firstStep(Collection $memberships): ?BotState
    {
        return match (true) {
            $memberships->contains(fn (Membership $m) => $m->unit_confirmed_at === null) => BotState::UNIT_CONFIRM,
            $memberships->contains(fn (Membership $m) => ! $m->acknowledgedPrivacyNotice()) => BotState::PRIVACY_NOTICE,
            default => null,
        };
    }

    /**
     * The question of the current step.
     */
    public static function prompt(BotConversation $conversation): string
    {
        return $conversation->state === BotState::UNIT_CONFIRM
            ? self::question(self::memberships($conversation)->whereNull('unit_confirmed_at'))
            : self::notice();
    }

    public static function notice(): string
    {
        $url = config('privacy.policy_url');

        return "*Aviso de privacidade*\n"
            .'Para atender seus pedidos, o condomínio usa seu nome, telefone, unidade e as mensagens que você envia aqui. '
            ."Esses dados não são usados para outros fins.\n"
            ."Política completa: {$url}\n"
            ."Dúvidas sobre seus dados: fale com o síndico.\n\n"
            .'Responda *1* para dizer que está ciente e continuar.';
    }

    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition
    {
        if (self::stale($conversation)) {
            return self::restart();
        }

        return $conversation->state === BotState::UNIT_CONFIRM
            ? $this->confirm($conversation, $input)
            : $this->acknowledge($conversation, $input);
    }

    public function back(BotConversation $conversation, BotContext $context): ?Transition
    {
        if (self::stale($conversation)) {
            return self::restart();
        }

        return Transition::reply(self::prompt($conversation));
    }

    /**
     * The links of this step changed with the conversation open (deactivated
     * or confirmed elsewhere): nothing left to ask here.
     */
    private static function stale(BotConversation $conversation): bool
    {
        $memberships = self::memberships($conversation);

        return $conversation->state === BotState::UNIT_CONFIRM
            ? $memberships->whereNull('unit_confirmed_at')->isEmpty()
            : $memberships->isEmpty();
    }

    /**
     * Ends the conversation: the next message starts over with the current
     * links. Not ABANDONED: that outcome is only for idle conversations.
     */
    private static function restart(): Transition
    {
        return Transition::reply('Seu cadastro foi atualizado. Envie uma nova mensagem para continuar.')
            ->end(ConversationOutcome::CANCELLED);
    }

    private function confirm(BotConversation $conversation, Input $input): Transition
    {
        $pending = self::memberships($conversation)->whereNull('unit_confirmed_at');

        return match (Options::pick($input, self::YES_NO, self::YES_NO_ALIASES)) {
            0 => $this->confirmed($conversation, $pending),
            1 => $this->denied($pending),
            default => Transition::reply('Não entendi. Responda *1* para Sim ou *2* para Não.', self::question($pending))->invalid(),
        };
    }

    /**
     * @param  Collection<int, Membership>  $pending
     */
    private function confirmed(BotConversation $conversation, Collection $pending): Transition
    {
        Membership::whereKey($pending->modelKeys())->whereNull('unit_confirmed_at')
            ->update(['unit_confirmed_at' => now()]);

        // Only now the name may be used.
        $name = self::firstName(self::memberships($conversation)->first()?->displayName());
        $hello = $name ? "Obrigado, {$name}! Cadastro confirmado." : 'Obrigado! Cadastro confirmado.';

        if (self::firstStep(self::memberships($conversation)) === BotState::PRIVACY_NOTICE) {
            return Transition::reply($hello, self::notice())->to(BotState::PRIVACY_NOTICE, $conversation->data);
        }

        return $this->done($conversation)->before($hello);
    }

    /**
     * "Não": nothing is shown; the links wait for the syndic (#44). Only
     * links the syndic can fix in the panel (residents, porters) are marked
     * as disputed: a syndic, landlord or admin link marked here would stay
     * locked out with no way back. Those are asked again next time.
     *
     * @param  Collection<int, Membership>  $pending
     */
    private function denied(Collection $pending): Transition
    {
        $disputable = $pending->whereIn('role', ResidentService::ROLES);

        if ($disputable->isEmpty()) {
            return Transition::reply('Obrigado por avisar. Por segurança, não vou mostrar nenhum dado. '
                .'Se o cadastro estiver errado, fale com a administração.')
                ->end(ConversationOutcome::CANCELLED);
        }

        Membership::whereKey($disputable->modelKeys())->whereNull('unit_disputed_at')
            ->update(['unit_disputed_at' => now()]);

        return Transition::reply('Obrigado por avisar. Por segurança, não vou mostrar nenhum dado. '
            .'Seu cadastro ficou marcado para o síndico revisar: fale com ele ou com a administração.')
            ->end(ConversationOutcome::CANCELLED);
    }

    private function acknowledge(BotConversation $conversation, Input $input): Transition
    {
        if (! in_array($input->normalized(), self::ACKNOWLEDGE, true)) {
            return Transition::reply('Para continuar, responda *1*.', self::notice())->invalid();
        }

        $version = config('privacy.notice_version');

        // Recorded once per link and version: a later answer keeps the first date.
        Membership::whereKey(self::memberships($conversation)->modelKeys())
            ->where(fn ($query) => $query->whereNull('privacy_notice_ack_at')
                ->orWhere('privacy_notice_version', '!=', $version)
                ->orWhereNull('privacy_notice_version'))
            ->update(['privacy_notice_ack_at' => now(), 'privacy_notice_version' => $version]);

        return $this->done($conversation)->before('Obrigado! Registrei que você está ciente do aviso.');
    }

    /**
     * Onboarding done: the unit question when there is more than one, else the menu.
     */
    private function done(BotConversation $conversation): Transition
    {
        $units = $conversation->data['units'] ?? [];

        return count($units) > 1
            ? Transition::reply(UnitChoiceHandler::question($units))->to(BotState::UNIT_CHOICE, ['units' => $units])
            : Transition::reply(Messages::menu($conversation))->to(BotState::MENU, []);
    }

    /**
     * "Você é da unidade Bloco A - 304?", or the list of links when there
     * is more than one, or one without a unit (syndic, porter).
     *
     * @param  Collection<int, Membership>  $memberships
     */
    private static function question(Collection $memberships): string
    {
        $intro = 'Olá! Antes de começar, preciso confirmar seu cadastro.';
        $labels = $memberships->map(fn (Membership $m) => $m->unit_id
            ? UnitChoiceHandler::labels([$m->unit_id])[0]
            : (self::ROLE_LABELS[$m->role] ?? 'Cadastro sem unidade'))->values()->all();

        $question = count($labels) === 1 && $memberships->first()->unit_id
            ? "Você é da unidade *{$labels[0]}*?"
            : 'Seu número está cadastrado neste condomínio como: *'.implode('*, *', $labels).'*. Está correto?';

        return Options::render("{$intro}\n{$question}", self::YES_NO);
    }

    /**
     * @return Collection<int, Membership>
     */
    private static function memberships(BotConversation $conversation): Collection
    {
        return Membership::with('user')
            ->whereKey($conversation->data['memberships'] ?? [])
            ->where('is_active', true)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    private static function firstName(?string $name): ?string
    {
        $first = trim(strtok(trim((string) $name), ' ') ?: '');

        return $first === '' ? null : $first;
    }
}
