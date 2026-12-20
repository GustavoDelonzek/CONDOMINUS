<?php

namespace App\Console\Commands;

use App\Models\Condominium;
use App\Services\Telemetry\TelemetryExport;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/**
 * Bot telemetry of the evaluation (#48) as anonymized CSV, in
 * storage/app/private/exports. See App\Services\Telemetry\TelemetryExport.
 *
 * --from and --to filter by the start of the conversation. A date alone
 * ("2027-01-10") is the whole day in the condominium's time zone
 * (America/Sao_Paulo without --condominium).
 *
 * The "conversation" and "attempt" columns count only the conversations
 * inside the filters, so they are relative to each export.
 */
class ExportTelemetry extends Command
{
    protected $signature = 'telemetry:export
                            {--condominium= : Only this condominium (id)}
                            {--from= : Conversations started on or after (date or date and time)}
                            {--to= : Conversations started on or before (date or date and time)}
                            {--labelled : Only participants with a test session label (telemetry:label)}';

    protected $description = 'Export the bot telemetry as anonymized CSV (per conversation and per participant and task)';

    private const DEFAULT_TIMEZONE = 'America/Sao_Paulo';

    public function handle(): int
    {
        $condominiumId = $this->option('condominium') ?: null;
        $timezone = self::DEFAULT_TIMEZONE;

        if ($condominiumId !== null) {
            $condominium = Str::isUuid($condominiumId) ? Condominium::find($condominiumId) : null;
            if (! $condominium) {
                $this->error('Condomínio não encontrado.');

                return self::FAILURE;
            }
            $timezone = $condominium->timezone ?: self::DEFAULT_TIMEZONE;
        }

        try {
            $from = $this->moment($this->option('from'), $timezone, endOfDay: false);
            $to = $this->moment($this->option('to'), $timezone, endOfDay: true);
        } catch (Throwable) {
            $this->error('Data inválida em --from/--to. Use AAAA-MM-DD ou AAAA-MM-DD HH:MM.');

            return self::FAILURE;
        }

        if ($from && $to && $from->gt($to)) {
            $this->error('--from é depois de --to.');

            return self::FAILURE;
        }

        $export = new TelemetryExport;
        if ($export->randomSalt) {
            $this->warn('TELEMETRY_EXPORT_SALT vazio: pseudônimos valem só para este export.');
        }

        $result = $export->export($condominiumId, $from, $to, (bool) $this->option('labelled'));

        $this->info("{$result['conversations']} conversa(s) de {$result['participants']} participante(s).");
        if ($result['open_skipped'] > 0) {
            $this->warn("{$result['open_skipped']} conversa(s) ainda aberta(s) ficaram de fora (rode bot:expire-conversations).");
        }
        $this->line($result['conversations_file']);
        $this->line($result['tasks_file']);

        return self::SUCCESS;
    }

    private function moment(?string $value, string $timezone, bool $endOfDay): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone);
            if (! $day || $day->format('Y-m-d') !== $value) {
                throw new \InvalidArgumentException('Invalid date.');
            }

            return $endOfDay ? $day->endOfDay() : $day;
        }

        return CarbonImmutable::parse($value, $timezone);
    }
}
