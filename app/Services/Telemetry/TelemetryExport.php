<?php

namespace App\Services\Telemetry;

use App\Bot\BotState;
use App\Bot\ConversationOutcome;
use App\Models\BotConversation;
use App\Models\TelemetrySessionLabel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Bot telemetry of the evaluation (#48) as two CSV files: one row per
 * conversation, and one per participant and task.
 *
 * A participant is a person in a condominium (as bot_conversations keys
 * them) and appears only as a pseudonym: an HMAC of the condominium and
 * user ids keyed by config('telemetry.export_salt'), and the test session
 * label ("P01") the researcher set with telemetry:label, if any. The files
 * carry no phone, name, message text or internal id: only enum values,
 * counts, times and the pseudonym.
 *
 * Only ended conversations are exported: an open one has no outcome yet
 * (run bot:expire-conversations first to close the idle ones). Rows
 * without a flow are time spent in the menu: they are in the conversation
 * file as task "menu" and left out of the per-task file. The answers to
 * an announcement of the syndic (#17) are in neither.
 *
 * A task is measured from the message that chose it (#98), which is its
 * first message: started_at, duration_seconds (to the end), active_seconds
 * (to the last message), resident_messages and invalid_inputs leave out
 * what came before. seconds_before_task is that time before: since the
 * conversation opened, often at the end of the previous task. All of them
 * but started_at are blank in tasks older than this measure, and blank
 * values are left out of the means and sums. Looking at a request in
 * "Meus pedidos" is completed when its status is shown, and ends there, in
 * time and counts, unless another action is concluded after it (#99).
 *
 * The "conversation" and "attempt" numbers are relative to the export:
 * they count only the conversations inside the filters (--from, --to,
 * --labelled), so the same conversation may get other numbers in an
 * export with other filters.
 */
class TelemetryExport
{
    public const CONVERSATION_COLUMNS = [
        'participant', 'session_label', 'conversation', 'task', 'attempt',
        'started_at', 'ended_at', 'outcome', 'resident_messages', 'invalid_inputs',
        'duration_seconds', 'active_seconds', 'seconds_before_task',
    ];

    public const TASK_COLUMNS = [
        'participant', 'session_label', 'task', 'attempts',
        'completed', 'refused', 'cancelled', 'abandoned', 'handoff', 'error',
        'success_rate', 'resident_messages', 'invalid_inputs',
        'duration_seconds_mean', 'completed_duration_seconds_mean',
    ];

    private const MENU = 'menu';

    private const START = 'coalesce(flow_started_at, started_at)';

    private string $salt;

    /** Whether the salt was drawn for this export (none configured). */
    public readonly bool $randomSalt;

    public function __construct(?string $salt = null)
    {
        $salt ??= (string) config('telemetry.export_salt');
        $this->randomSalt = $salt === '';
        $this->salt = $this->randomSalt ? Str::random(40) : $salt;
    }

    /**
     * Write both files and return what was written.
     *
     * @return array{conversations_file: string, tasks_file: string, conversations: int, participants: int, open_skipped: int}
     */
    public function export(?string $condominiumId, ?CarbonImmutable $from, ?CarbonImmutable $to, bool $labelledOnly = false, ?CarbonImmutable $now = null): array
    {
        $rows = $this->conversationRows($condominiumId, $from, $to, $labelledOnly);

        $directory = trim((string) config('telemetry.export_directory'), '/');
        $stamp = ($now ?? CarbonImmutable::now())->utc()->format('Ymd-His');
        $conversationsFile = "{$directory}/telemetry-{$stamp}-conversations.csv";
        $tasksFile = "{$directory}/telemetry-{$stamp}-tasks.csv";

        $disk = Storage::disk('local');
        $disk->put($conversationsFile, $this->csv(self::CONVERSATION_COLUMNS, $rows));
        $disk->put($tasksFile, $this->csv(self::TASK_COLUMNS, $this->taskRows($rows)));

        return [
            'conversations_file' => $disk->path($conversationsFile),
            'tasks_file' => $disk->path($tasksFile),
            'conversations' => $rows->count(),
            'participants' => $rows->pluck('participant')->unique()->count(),
            'open_skipped' => $this->openCount($condominiumId, $from, $to, $labelledOnly),
        ];
    }

    /** Open conversations in the filters, which the export leaves out. */
    private function openCount(?string $condominiumId, ?CarbonImmutable $from, ?CarbonImmutable $to, bool $labelledOnly): int
    {
        $open = $this->scope($condominiumId, $from, $to)->whereNull('ended_at');
        if (! $labelledOnly) {
            return $open->count();
        }

        $labels = $this->labels($condominiumId);

        return $open->get(['condominium_id', 'user_id'])
            ->filter(fn (BotConversation $c) => $labels->has($this->key($c->condominium_id, $c->user_id)))
            ->count();
    }

    /**
     * Session labels keyed by participant.
     *
     * @return Collection<string, string>
     */
    private function labels(?string $condominiumId): Collection
    {
        return TelemetrySessionLabel::query()
            ->when($condominiumId, fn ($q) => $q->where('condominium_id', $condominiumId))
            ->get(['condominium_id', 'user_id', 'label'])
            ->mapWithKeys(fn (TelemetrySessionLabel $l) => [$this->key($l->condominium_id, $l->user_id) => $l->label]);
    }

    /**
     * One row per ended conversation, oldest first, numbered in that order
     * (numbers relative to this export's filters).
     *
     * @return Collection<int, array<string, int|string>>
     */
    public function conversationRows(?string $condominiumId, ?CarbonImmutable $from, ?CarbonImmutable $to, bool $labelledOnly = false): Collection
    {
        $labels = $this->labels($condominiumId);

        $conversations = $this->scope($condominiumId, $from, $to)
            ->whereNotNull('ended_at')
            ->with('condominium:id,timezone')
            ->orderByRaw(self::START)
            ->orderBy('id')
            ->get(['id', 'condominium_id', 'user_id', 'flow', 'outcome', 'message_count', 'invalid_input_count', 'flow_message_offset', 'flow_invalid_offset', 'goal_message_count', 'goal_invalid_count', 'started_at', 'flow_started_at', 'last_activity_at', 'ended_at']);

        $attempts = [];
        $number = 0;

        return $conversations
            ->filter(fn (BotConversation $c) => ! $labelledOnly || $labels->has($this->key($c->condominium_id, $c->user_id)))
            ->map(function (BotConversation $c) use ($labels, &$attempts, &$number) {
                $key = $this->key($c->condominium_id, $c->user_id);
                $task = $c->flow?->value ?? self::MENU;
                $attempts[$key][$task] = ($attempts[$key][$task] ?? 0) + 1;
                $timezone = $c->condominium?->timezone ?? 'America/Sao_Paulo';

                $start = $c->flow_started_at ?? $c->started_at;
                $measured = $c->flow === null || $c->flow_started_at !== null;
                $duration = $this->seconds($start, $c->ended_at);

                return [
                    'participant' => $this->pseudonym($key),
                    'session_label' => $labels->get($key, ''),
                    'conversation' => ++$number,
                    'task' => $task,
                    'attempt' => $attempts[$key][$task],
                    'started_at' => $start->setTimezone($timezone)->toIso8601String(),
                    'ended_at' => $c->ended_at->setTimezone($timezone)->toIso8601String(),
                    'outcome' => $c->outcome->value,
                    'resident_messages' => $measured ? ($c->goal_message_count ?? $c->message_count) - $c->flow_message_offset : '',
                    'invalid_inputs' => $measured ? ($c->goal_invalid_count ?? $c->invalid_input_count) - $c->flow_invalid_offset : '',
                    'duration_seconds' => $measured ? $duration : '',
                    'active_seconds' => $measured ? min($duration, $this->seconds($start, $c->last_activity_at)) : '',
                    'seconds_before_task' => $c->flow_started_at ? $this->seconds($c->started_at, $c->flow_started_at) : '',
                ];
            })
            ->values();
    }

    /**
     * One row per participant and task (conversations with a flow).
     *
     * @param  Collection<int, array<string, int|string>>  $rows
     * @return Collection<int, array<string, int|string>>
     */
    public function taskRows(Collection $rows): Collection
    {
        return $rows
            ->where('task', '!=', self::MENU)
            ->groupBy(fn (array $row) => $row['participant'].'|'.$row['task'])
            ->map(function (Collection $group) {
                $first = $group->first();
                $attempts = $group->count();
                $completed = $group->where('outcome', ConversationOutcome::COMPLETED->value);
                $measured = $group->where('duration_seconds', '!==', '');

                $row = [
                    'participant' => $first['participant'],
                    'session_label' => $first['session_label'],
                    'task' => $first['task'],
                    'attempts' => $attempts,
                ];
                foreach (ConversationOutcome::cases() as $outcome) {
                    $row[$outcome->value] = $group->where('outcome', $outcome->value)->count();
                }

                return $row + [
                    'success_rate' => number_format($completed->count() / $attempts, 2, '.', ''),
                    'resident_messages' => $measured->isEmpty() ? '' : $measured->sum('resident_messages'),
                    'invalid_inputs' => $measured->isEmpty() ? '' : $measured->sum('invalid_inputs'),
                    'duration_seconds_mean' => $this->meanDuration($measured),
                    'completed_duration_seconds_mean' => $this->meanDuration($measured->where('outcome', ConversationOutcome::COMPLETED->value)),
                ];
            })
            ->sortBy([['session_label', 'asc'], ['participant', 'asc'], ['task', 'asc']])
            ->values();
    }

    /**
     * Conversations (their task, if any) started in [from, to] in the condominium (all when null).
     * The bounds go in UTC: the query binding drops the offset, so a moment
     * in the condominium's zone would be read as UTC.
     */
    private function scope(?string $condominiumId, ?CarbonImmutable $from, ?CarbonImmutable $to)
    {
        return BotConversation::query()
            // The answer to an announcement (#17) is not a task nor time in the menu.
            ->where('state', '!=', BotState::ANNOUNCEMENT->value)
            ->when($condominiumId, fn ($q) => $q->where('condominium_id', $condominiumId))
            ->when($from, fn ($q) => $q->whereRaw(self::START.' >= ?', [$from->utc()]))
            ->when($to, fn ($q) => $q->whereRaw(self::START.' <= ?', [$to->utc()]));
    }

    private function key(string $condominiumId, string $userId): string
    {
        return $condominiumId.'|'.$userId;
    }

    private function pseudonym(string $key): string
    {
        return 'u_'.substr(hash_hmac('sha256', $key, $this->salt), 0, 12);
    }

    /** @param Collection<int, array<string, int|string>> $rows */
    private function meanDuration(Collection $rows): int|string
    {
        return $rows->isEmpty() ? '' : (int) round($rows->avg('duration_seconds'));
    }

    private function seconds(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return max(0, $to->getTimestamp() - $from->getTimestamp());
    }

    /**
     * @param  list<string>  $columns
     * @param  Collection<int, array<string, int|string>>  $rows
     */
    private function csv(array $columns, Collection $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $columns, escape: '');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn (string $column) => $row[$column], $columns), escape: '');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
