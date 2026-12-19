<?php

namespace App\Bot\Handlers;

use App\Bot\BotContext;
use App\Bot\Input;
use App\Bot\Transition;
use App\Models\BotConversation;

/**
 * Handles a message for some states of the conversation. Reads the
 * conversation, never saves it: the returned Transition says what changes.
 */
interface StateHandler
{
    public function handle(BotConversation $conversation, Input $input, BotContext $context): Transition;
}
