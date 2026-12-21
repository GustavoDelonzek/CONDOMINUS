<?php

namespace App\Http\Services;

use App\Enums\AnnouncementRecipientStatus;
use App\Enums\MessageStatus;
use App\Exceptions\ApiErrorCode;
use App\Exceptions\CodedUnprocessableEntityHttpException;
use App\Jobs\SendAnnouncements;
use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\Condominium;
use App\Models\Membership;
use App\Services\Announcements\AnnouncementAudience;
use App\Support\ListingFilters;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Announcements of the syndic on WhatsApp (#17), for the panel. Creating
 * one picks its recipients and starts the gradual sending
 * (SendAnnouncements); the listing and the detail show where each person
 * stands.
 */
class AnnouncementService
{
    /** A message of the recipient that the reliable sending (#36) gave up on. */
    private const FAILED_LOG_SQL = 'EXISTS (SELECT 1 FROM message_logs WHERE message_logs.id = announcement_recipients.message_log_id AND message_logs.status = ?)';

    public function __construct(private readonly AnnouncementAudience $audience) {}

    public function getAll(array $filters): LengthAwarePaginator
    {
        $condominiumId = data_get($filters, 'membership')->condominium_id;

        return $this->withCounts(Announcement::query()->where('condominium_id', $condominiumId))
            ->with(['author', 'block'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) data_get($filters, 'per_page', 15));
    }

    public function show(Announcement $announcement): Announcement
    {
        /** @var Announcement $announcement */
        $announcement = $this->withCounts(Announcement::query()->whereKey($announcement->id))
            ->with(['author', 'block', 'recipients.user', 'recipients.messageLog'])
            ->firstOrFail();

        // The name and units this condominium gave each person (#15), also
        // of someone removed since: never the name another condominium gave.
        $links = Membership::withTrashed()
            ->where('condominium_id', $announcement->condominium_id)
            ->whereIn('user_id', $announcement->recipients->pluck('user_id'))
            ->with(['user', 'unit.block'])
            ->orderByRaw('deleted_at IS NULL DESC')
            ->orderByDesc('is_active')
            ->get()
            ->groupBy('user_id');

        foreach ($announcement->recipients as $recipient) {
            $own = $links->get($recipient->user_id, collect());
            $recipient->setAttribute('full_name', $own->first()?->displayName() ?? $recipient->user?->full_name);
            $recipient->setAttribute('units', $own
                ->filter(fn (Membership $link) => $link->deleted_at === null && $link->is_active)
                ->pluck('unit')->filter()->values());
        }

        $announcement->setRelation('recipients', $announcement->recipients
            ->sortBy(fn (AnnouncementRecipient $r) => Str::lower((string) $r->getAttribute('full_name')))
            ->values());

        return $announcement;
    }

    /**
     * Creates the announcement and its recipients, and starts the sending.
     * At most config('announcements.daily_announcements') a day per
     * condominium (its zone); none without anyone to send it to.
     */
    public function store(array $data): Announcement
    {
        $membership = data_get($data, 'membership');
        $condominiumId = $membership->condominium_id;

        $announcement = DB::transaction(function () use ($data, $membership, $condominiumId) {
            // One creation at a time per condominium: the daily limit holds.
            Condominium::query()->whereKey($condominiumId)->lockForUpdate()->first();

            $limit = (int) config('announcements.daily_announcements');
            $startOfDay = CarbonImmutable::now(ListingFilters::timezone($condominiumId))->startOfDay()->utc();

            if (Announcement::query()->where('condominium_id', $condominiumId)->where('created_at', '>=', $startOfDay)->count() >= $limit) {
                throw new CodedUnprocessableEntityHttpException(
                    ApiErrorCode::ANNOUNCEMENT_DAILY_LIMIT,
                    "Limite de {$limit} comunicados por dia atingido. Tente novamente amanhã.",
                );
            }

            $announcement = Announcement::create([
                'condominium_id' => $condominiumId,
                'author_id' => $membership->user_id,
                'title' => trim($data['title']),
                'body' => trim($data['body']),
                'audience' => $data['audience'],
                'block_id' => $data['audience'] === Announcement::AUDIENCE_BLOCK ? $data['block_id'] : null,
            ]);

            $userIds = $this->audience->userIds($announcement);

            if ($userIds === []) {
                throw new CodedUnprocessableEntityHttpException(
                    ApiErrorCode::ANNOUNCEMENT_NO_RECIPIENTS,
                    'Nenhum morador ativo com telefone para receber este comunicado.',
                );
            }

            $optedOut = array_flip($this->audience->optedOut($condominiumId, $userIds));
            $now = now();

            foreach (array_chunk($userIds, 500) as $chunk) {
                AnnouncementRecipient::insert(array_map(fn (string $userId) => [
                    'id' => (string) Str::uuid7(),
                    'announcement_id' => $announcement->id,
                    'user_id' => $userId,
                    'status' => isset($optedOut[$userId])
                        ? AnnouncementRecipientStatus::OPTED_OUT->value
                        : AnnouncementRecipientStatus::PENDING->value,
                    'confirmation_requested' => false,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }

            SendAnnouncements::dispatch($condominiumId)->afterCommit();

            return $announcement;
        });

        return $this->show($announcement);
    }

    /**
     * Recipients per status, as the panel shows them (a sent message that
     * failed is failed), and how many confirmed the reading. Also read by
     * the activity of the panel's home (FRONTEND#61).
     *
     * @param  Builder<Announcement>  $query
     * @return Builder<Announcement>
     */
    public function withCounts(Builder $query): Builder
    {
        $failed = [MessageStatus::FAILED->value];

        return $query->withCount([
            'recipients as recipients_total',
            'recipients as recipients_pending' => fn ($q) => $q->where('status', AnnouncementRecipientStatus::PENDING->value),
            'recipients as recipients_sent' => fn ($q) => $q->where('status', AnnouncementRecipientStatus::SENT->value)
                ->whereRaw('NOT '.self::FAILED_LOG_SQL, $failed),
            'recipients as recipients_failed' => fn ($q) => $q->where(fn ($q) => $q
                ->where('status', AnnouncementRecipientStatus::FAILED->value)
                ->orWhere(fn ($q) => $q->where('status', AnnouncementRecipientStatus::SENT->value)->whereRaw(self::FAILED_LOG_SQL, $failed))),
            'recipients as recipients_opted_out' => fn ($q) => $q->where('status', AnnouncementRecipientStatus::OPTED_OUT->value),
            'recipients as recipients_confirmed' => fn ($q) => $q->whereNotNull('confirmed_at'),
        ]);
    }
}
