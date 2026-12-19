<?php

namespace App\Bot;

use App\Models\Condominium;

/**
 * What the handlers may need besides the conversation itself.
 */
final class BotContext
{
    private ?string $timezone = null;

    public function __construct(public readonly string $condominiumId) {}

    /**
     * The condominium's IANA time zone, for reading and showing dates (#37).
     */
    public function timezone(): string
    {
        return $this->timezone ??= Condominium::whereKey($this->condominiumId)->value('timezone') ?? 'America/Sao_Paulo';
    }
}
