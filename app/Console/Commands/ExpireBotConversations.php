<?php

namespace App\Console\Commands;

use App\Models\BotConversation;
use Illuminate\Console\Command;

/**
 * Closes bot conversations left idle past their deadline (#43, #48), so the
 * telemetry does not keep them open until the resident writes again, which
 * may be never. The engine does the same when the next message arrives;
 * both go through BotConversation::expire(), which only acts on rows still
 * open and idle in the database.
 */
class ExpireBotConversations extends Command
{
    protected $signature = 'bot:expire-conversations';

    protected $description = 'Close bot conversations idle for more than 30 minutes';

    public function handle(): int
    {
        $closed = 0;

        BotConversation::expired()->chunkById(200, function ($conversations) use (&$closed) {
            foreach ($conversations as $conversation) {
                $closed += (int) $conversation->expire();
            }
        });

        $this->info("{$closed} conversation(s) expired.");

        return self::SUCCESS;
    }
}
