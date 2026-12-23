<?php

namespace App\Bot;

/**
 * What a handler decided for one message: the replies, and how the
 * conversation moves on. Handlers return it; BotEngine applies it, so the
 * handlers never save the conversation themselves.
 */
final class Transition
{
    /** @var list<string> */
    public array $messages = [];

    public ?BotState $state = null;

    /** @var array<string, mixed>|null replaces the conversation data when set */
    public ?array $data = null;

    public ?BotFlow $flow = null;

    /** Sets the unit the resident speaks for (UNIT_CHOICE). */
    public ?string $unitId = null;

    /** Ends the conversation with this outcome. */
    public ?ConversationOutcome $outcome = null;

    /** Opens a new conversation in this state after ending the current one. */
    public ?BotState $continueIn = null;

    /** The task of the conversation opened in continueIn, if it starts one. */
    public ?BotFlow $continueFlow = null;

    /** Data of the conversation opened in continueIn. */
    public ?array $continueData = null;

    /**
     * The message is not an answer to the step (#29): the conversation is
     * let go of and the message handled as the first of a new one.
     */
    public bool $letGo = false;

    /** What the resident came for was delivered, even if the task goes on (#99). */
    public bool $goalReached = false;

    /** The message did not fit the step (#48: invalid_input_count). */
    public bool $invalid = false;

    public static function reply(string ...$messages): self
    {
        $transition = new self;
        $transition->messages = array_values($messages);

        return $transition;
    }

    public function then(string ...$messages): self
    {
        array_push($this->messages, ...$messages);

        return $this;
    }

    /** Messages sent before the ones already in the transition. */
    public function before(string ...$messages): self
    {
        array_unshift($this->messages, ...$messages);

        return $this;
    }

    /** @param array<string, mixed>|null $data */
    public function to(BotState $state, ?array $data = null): self
    {
        $this->state = $state;
        $this->data = $data;

        return $this;
    }

    public function withData(array $data): self
    {
        $this->data = $data;

        return $this;
    }

    public function forUnit(string $unitId): self
    {
        $this->unitId = $unitId;

        return $this;
    }

    public function flow(BotFlow $flow): self
    {
        $this->flow = $flow;

        return $this;
    }

    /** @param array<string, mixed>|null $continueData */
    public function end(ConversationOutcome $outcome, ?BotState $continueIn = null, ?BotFlow $continueFlow = null, ?array $continueData = null): self
    {
        $this->outcome = $outcome;
        $this->continueIn = $continueIn;
        $this->continueFlow = $continueFlow;
        $this->continueData = $continueData;

        return $this;
    }

    /** See $letGo. */
    public static function letGo(): self
    {
        $transition = new self;
        $transition->letGo = true;

        return $transition;
    }

    /** See $goalReached. */
    public function goalReached(): self
    {
        $this->goalReached = true;

        return $this;
    }

    public function invalid(): self
    {
        $this->invalid = true;

        return $this;
    }
}
