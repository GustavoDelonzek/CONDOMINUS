<?php

namespace App\Console\Commands;

use App\Enums\AnnouncementRecipientStatus;
use App\Jobs\SendAnnouncements as SendAnnouncementsJob;
use App\Models\Announcement;
use Illuminate\Console\Command;

/**
 * Starts the gradual sending of the announcements (#17) of every
 * condominium with someone still to be written to: in the morning, after
 * the daily limit or the quiet hours stopped it, or after an error. A
 * chain already running drops the dispatch (the job is unique).
 */
class SendAnnouncements extends Command
{
    protected $signature = 'announcements:send';

    protected $description = 'Resume the gradual sending of the announcements with pending recipients';

    public function handle(): int
    {
        $condominiums = Announcement::query()
            ->whereHas('recipients', fn ($query) => $query->where('status', AnnouncementRecipientStatus::PENDING->value))
            ->distinct()
            ->pluck('condominium_id');

        foreach ($condominiums as $condominiumId) {
            SendAnnouncementsJob::dispatch($condominiumId);
        }

        $this->info($condominiums->count().' condominium(s) with pending announcements.');

        return self::SUCCESS;
    }
}
