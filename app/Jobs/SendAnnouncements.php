<?php

namespace App\Jobs;

use App\Services\Announcements\AnnouncementSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * One step of the gradual sending of a condominium's announcements (#17):
 * sends the next message (AnnouncementSender) and queues itself again
 * 20 to 45 seconds later while there is something to send.
 *
 * Unique per condominium until it runs: a dispatch while the next step is
 * waiting in the queue is dropped, so the announcements of a condominium
 * go out one at a time, in a single chain. Not retried: an error stops
 * the chain and announcements:send (hourly) starts it again.
 */
class SendAnnouncements implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** The lock goes away if a step is lost; the hourly command starts over. */
    public int $uniqueFor = 3600;

    public function __construct(public readonly string $condominiumId)
    {
        $this->onQueue('notifications');
    }

    public function uniqueId(): string
    {
        return $this->condominiumId;
    }

    public function handle(AnnouncementSender $sender): void
    {
        $delay = $sender->sendNext($this->condominiumId);

        if ($delay !== null) {
            self::dispatch($this->condominiumId)->delay($delay);
        }
    }
}
