<?php

namespace App\Console\Commands;

use App\Enums\ReservationStatus;
use App\Support\ProtocolNumber;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Run before the first `migrate` on a database with old reservations (#78).
 *
 * The migration 2026_12_19_000009 makes start_time, end_time and status
 * NOT NULL, adds CHECKs and the exclusion constraint reservations_no_overlap
 * (#10). Old data that breaks any of them aborts the migrate (23502, 23514,
 * 23P01). This lists those rows without changing anything; with --fix it
 * resolves what has a deterministic answer, in one transaction:
 *
 * - overlaps between pending, confirmed and blocked of the same area: the
 *   oldest by created_at (then id) keeps the period, each later one that
 *   overlaps a kept one is canceled with a system reason;
 * - status null: canceled with a system reason.
 *
 * Null start/end, end <= start and an unknown status have no safe answer:
 * they are listed for a manual fix and the command fails.
 *
 * It reads and writes the table with the query builder and checks which
 * columns exist, so it runs on the schema before the migration as well as
 * after it. The output carries ids, protocol and times only: no names,
 * phones or notes of the resident.
 */
class CheckReservationIntegrity extends Command
{
    protected $signature = 'reservations:check-integrity
                            {--fix : Cancel the overlapping and the status-less reservations (in one transaction)}';

    protected $description = 'List (and with --fix resolve) reservations that would break the reservation constraints';

    private const TABLE = 'reservations';

    public function handle(): int
    {
        $fix = (bool) $this->option('fix');

        $result = DB::transaction(function () use ($fix) {
            $overlaps = $this->overlaps($fix);
            $nullStatus = $this->nullStatus($fix);
            $manual = $this->manual();

            if ($fix) {
                $this->cancel($overlaps, $nullStatus);
            }

            return compact('overlaps', 'nullStatus', 'manual');
        });

        $this->report($result['overlaps'], $result['nullStatus'], $result['manual'], $fix);

        if ($result['manual']->isNotEmpty()) {
            return self::FAILURE;
        }

        if (! $fix && ($result['overlaps']->isNotEmpty() || $result['nullStatus']->isNotEmpty())) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Per area, from the oldest: a reservation is kept unless it overlaps
     * ([start, end), as the constraint) one already kept. Overlap is not
     * transitive, so comparing with the kept ones (not just the previous)
     * leaves the kept set free of overlaps.
     *
     * @return Collection<int, array{row: object, kept: object}> the ones to cancel
     */
    private function overlaps(bool $lock): Collection
    {
        $query = DB::table(self::TABLE)
            ->whereIn('status', ReservationStatus::values(ReservationStatus::holding()))
            ->whereNotNull('start_time')
            ->whereNotNull('end_time')
            ->whereColumn('end_time', '>', 'start_time')
            ->orderBy('common_area_id')
            ->orderByRaw('created_at ASC NULLS LAST')
            ->orderBy('id');

        if (Schema::hasColumn(self::TABLE, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        if ($lock) {
            $query->lockForUpdate();
        }

        $losers = collect();

        foreach ($query->get()->groupBy('common_area_id') as $rows) {
            $kept = [];

            foreach ($rows as $row) {
                $start = CarbonImmutable::parse($row->start_time);
                $end = CarbonImmutable::parse($row->end_time);

                $conflict = collect($kept)->first(fn (array $k) => $start->lt($k['end']) && $k['start']->lt($end));

                if ($conflict !== null) {
                    $losers->push(['row' => $row, 'kept' => $conflict['row']]);

                    continue;
                }

                $kept[] = ['row' => $row, 'start' => $start, 'end' => $end];
            }
        }

        return $losers;
    }

    /** @return Collection<int, object> rows with a null status, all of them can be canceled */
    private function nullStatus(bool $lock): Collection
    {
        $query = DB::table(self::TABLE)->whereNull('status')->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    /**
     * Rows only a person can fix. Soft-deleted ones included: NOT NULL and
     * CHECK apply to them too.
     *
     * @return Collection<int, array{row: object, problem: string}>
     */
    private function manual(): Collection
    {
        $valid = array_map(fn (ReservationStatus $s) => $s->value, ReservationStatus::cases());

        return DB::table(self::TABLE)
            ->where(fn ($q) => $q
                ->whereNull('start_time')
                ->orWhereNull('end_time')
                ->orWhereColumn('end_time', '<=', 'start_time')
                ->orWhere(fn ($q) => $q->whereNotNull('status')->whereNotIn('status', $valid)))
            ->orderBy('id')
            ->get()
            ->map(fn (object $row) => ['row' => $row, 'problem' => match (true) {
                $row->start_time === null || $row->end_time === null => 'início ou fim nulo',
                $row->status !== null && ! in_array($row->status, $valid, true) => "status desconhecido \"{$row->status}\"",
                default => 'fim não é depois do início',
            }]);
    }

    /**
     * Cancels as the system (canceled_by null). The reason goes to
     * cancel_reason; on the schema before the migration, which has no
     * cancel columns yet, to decision_reason, but only when the row has no
     * decision of the syndic (it would overwrite his reason and date, with
     * decided_by still pointing to him). Each change is logged too.
     *
     * @param  Collection<int, array{row: object, kept: object}>  $overlaps
     * @param  Collection<int, object>  $nullStatus
     */
    private function cancel(Collection $overlaps, Collection $nullStatus): void
    {
        foreach ($overlaps as $overlap) {
            $this->cancelRow(
                $overlap['row'],
                'Cancelada pelo sistema: conflito de horário com a reserva '.$this->label($overlap['kept']).', feita antes.',
                ['kept_reservation_id' => $overlap['kept']->id],
            );
        }

        foreach ($nullStatus as $row) {
            $this->cancelRow($row, 'Cancelada pelo sistema: reserva sem status.');
        }
    }

    private function cancelRow(object $row, string $reason, array $context = []): void
    {
        $changes = ['status' => ReservationStatus::CANCELED->value, 'updated_at' => now()];

        if (Schema::hasColumn(self::TABLE, 'cancel_reason')) {
            $changes += ['canceled_at' => now(), 'cancel_reason' => $reason];
        } elseif (Schema::hasColumn(self::TABLE, 'decision_reason')
            && ($row->decision_reason ?? null) === null
            && ($row->decided_at ?? null) === null) {
            $changes += ['decided_at' => now(), 'decision_reason' => $reason];
        }

        DB::table(self::TABLE)->where('id', $row->id)->update($changes);

        Log::warning('reservations:check-integrity canceled a reservation', [
            'reservation_id' => $row->id,
            'previous_status' => $row->status,
            'reason' => $reason,
            ...$context,
        ]);
    }

    /**
     * @param  Collection<int, array{row: object, kept: object}>  $overlaps
     * @param  Collection<int, object>  $nullStatus
     * @param  Collection<int, array{row: object, problem: string}>  $manual
     */
    private function report(Collection $overlaps, Collection $nullStatus, Collection $manual, bool $fixed): void
    {
        if ($overlaps->isEmpty() && $nullStatus->isEmpty() && $manual->isEmpty()) {
            $this->info('Nenhuma reserva viola as restrições. Pode rodar o migrate.');

            return;
        }

        $action = $fixed ? 'canceladas' : 'seriam canceladas com --fix';
        $headers = ['id', 'protocolo', 'área', 'status', 'início', 'fim', 'criada em'];

        if ($overlaps->isNotEmpty()) {
            $this->warn("Sobrepostas a uma reserva mais antiga da mesma área ({$overlaps->count()}, {$action}):");
            $this->table(
                [...$headers, 'mantida'],
                $overlaps->map(fn (array $o) => [...$this->columns($o['row']), $this->label($o['kept'])])->all(),
            );
        }

        if ($nullStatus->isNotEmpty()) {
            $this->warn("Sem status ({$nullStatus->count()}, {$action}):");
            $this->table($headers, $nullStatus->map(fn (object $row) => $this->columns($row))->all());
        }

        if ($manual->isNotEmpty()) {
            $this->error("Precisam de correção manual antes do migrate ({$manual->count()}):");
            $this->table(
                [...$headers, 'problema'],
                $manual->map(fn (array $m) => [...$this->columns($m['row']), $m['problem']])->all(),
            );
        }

        if (! $fixed && ($overlaps->isNotEmpty() || $nullStatus->isNotEmpty())) {
            $this->line('Nada foi alterado. Rode com --fix para cancelar as listadas acima.');
        }
    }

    /** @return list<string|null> */
    private function columns(object $row): array
    {
        return [
            $row->id,
            $this->label($row),
            $row->common_area_id,
            $row->status ?? '(nulo)',
            $row->start_time ?? '(nulo)',
            $row->end_time ?? '(nulo)',
            $row->created_at ?? '(nulo)',
        ];
    }

    /** The protocol (RS-17) when the schema has it, else the id. */
    private function label(object $row): string
    {
        return isset($row->number)
            ? ProtocolNumber::format(ProtocolNumber::RESERVATION, (int) $row->number)
            : $row->id;
    }
}
