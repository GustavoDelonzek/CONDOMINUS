<?php

namespace App\Console\Commands;

use App\Models\Membership;
use App\Models\TelemetrySessionLabel;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Tie a participant of the evaluation to a test session label ("P01"),
 * which the telemetry export (#48) carries and the SUS/CUQ answers carry
 * too, so both can be crossed with no phone or name in either. The phone
 * is typed here only to find the person; it is not stored with the label
 * nor printed back in full.
 */
class LabelTelemetryParticipant extends Command
{
    protected $signature = 'telemetry:label
                            {phone : WhatsApp number of the participant}
                            {label? : Test session label, e.g. P01}
                            {--condominium= : Condominium of the test (id)}
                            {--remove : Remove the participant\'s label}';

    protected $description = 'Set the test session label (e.g. P01) of a participant for the telemetry export';

    public function handle(): int
    {
        $condominiumId = (string) $this->option('condominium');
        if (! Str::isUuid($condominiumId)) {
            $this->error('Informe --condominium com o id do condomínio.');

            return self::FAILURE;
        }

        $phone = Phone::normalize((string) $this->argument('phone'));

        if ($this->option('remove')) {
            // No active membership needed: the participant may have left
            // the condominium after the test session.
            $user = $phone ? User::withTrashed()->where('phone_number', $phone)->first() : null;
            if (! $user) {
                $this->error('Nenhum usuário com esse telefone.');

                return self::FAILURE;
            }
            TelemetrySessionLabel::where('condominium_id', $condominiumId)->where('user_id', $user->id)->delete();
            $this->info('Rótulo removido de '.Phone::mask($phone).'.');

            return self::SUCCESS;
        }

        $user = $phone ? User::where('phone_number', $phone)->first() : null;
        $member = $user && Membership::query()
            ->where('user_id', $user->id)
            ->where('condominium_id', $condominiumId)
            ->where('is_active', true)
            ->exists();

        if (! $member) {
            $this->error('Nenhum vínculo ativo com esse telefone nesse condomínio.');

            return self::FAILURE;
        }

        $masked = Phone::mask($phone);

        $label = Str::upper(trim((string) $this->argument('label')));
        if (! preg_match(TelemetrySessionLabel::PATTERN, $label)) {
            $this->error('Rótulo inválido: use um código curto, como P01 (letras, números, "-" ou "_", até 16).');

            return self::FAILURE;
        }

        $taken = TelemetrySessionLabel::where('condominium_id', $condominiumId)
            ->where('label', $label)
            ->where('user_id', '!=', $user->id)
            ->exists();
        if ($taken) {
            $this->error("O rótulo {$label} já é de outro participante.");

            return self::FAILURE;
        }

        try {
            TelemetrySessionLabel::updateOrCreate(
                ['condominium_id' => $condominiumId, 'user_id' => $user->id],
                ['label' => $label],
            );
        } catch (UniqueConstraintViolationException) {
            $this->error("O rótulo {$label} já é de outro participante.");

            return self::FAILURE;
        }
        $this->info("{$masked} agora é {$label}.");

        return self::SUCCESS;
    }
}
