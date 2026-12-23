<?php

namespace Database\Seeders;

use App\Enums\MembershipRelationship;
use App\Enums\OccurrenceActor;
use App\Enums\OccurrenceCategory;
use App\Enums\OccurrenceCloseReason;
use App\Enums\OccurrenceEventType;
use App\Enums\OccurrenceStatus;
use App\Enums\ReservationStatus;
use App\Http\Enums\EnumRoleUser;
use App\Http\Services\OccurrenceService;
use App\Models\Block;
use App\Models\CommonArea;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Demonstration condominium for the sessions with users (#52):
 *
 *   php artisan db:seed --class=DemoSeeder
 *
 * Apart from DatabaseSeeder (dev and QA data), which it does not touch.
 * Idempotent: people, units and areas are found by their natural keys and
 * never overwritten (changes made in the panel stay; a person removed in
 * the panel is not brought back); each old occurrence and reservation is
 * created once, found again by its text. The history is dated relative to
 * the first run.
 *
 * The "live" reservations (the approval queue and the confirmed ones ahead)
 * are refreshed on each run: the scheduler expires a pending request 48h
 * after it was made, so rerunning before a session brings the queue back.
 *
 * Also one porter (#90), who uses only the bot.
 *
 * Every phone is fictitious (+55 11 90000-01xx). No bot conversation nor
 * message log is seeded: those are the telemetry of the evaluation (#48)
 * and must hold only what the participants did. The syndic is not told of
 * new occurrences: their phone is fictitious too.
 */
class DemoSeeder extends Seeder
{
    public const CONDOMINIUM = 'Residencial Jardim das Palmeiras';

    public const TIMEZONE = 'America/Sao_Paulo';

    public const SYNDIC_EMAIL = 'sindico@demo.condominus.test';

    /** Fictitious, like every phone of the seed. */
    public const PORTER_PHONE = '+5511900000111';

    private Condominium $condominium;

    private User $syndic;

    /** The moment of the run: the history is dated back from it. */
    private CarbonImmutable $now;

    /** @var array<string, Unit> by "A-101" */
    private array $units = [];

    /** @var array<string, CommonArea> by name */
    private array $areas = [];

    /** @var array<string, array{user: User, unit: Unit}> by first name */
    private array $residents = [];

    public function run(): void
    {
        $previousNow = Carbon::getTestNow();
        $this->now = CarbonImmutable::now();

        try {
            DB::transaction(function () {
                $this->seedCondominium();
                $this->seedSyndic();
                $this->seedResidents();
                $this->seedPorter();
                $this->seedCommonAreas();
                $this->seedOccurrences();
                $this->seedReservations();
            });
        } finally {
            Carbon::setTestNow($previousNow);
        }
    }

    private function seedCondominium(): void
    {
        $this->condominium = Condominium::firstOrCreate(
            ['name' => self::CONDOMINIUM],
            ['address_full' => 'Rua das Palmeiras, 450 - Vila Exemplo, São Paulo/SP', 'timezone' => self::TIMEZONE]
        );

        // Two blocks, four floors, two apartments per floor: 16 units.
        foreach (['A', 'B'] as $letter) {
            $block = Block::firstOrCreate(['condominium_id' => $this->condominium->id, 'name' => "Bloco {$letter}"]);

            foreach (range(1, 4) as $floor) {
                foreach ([1, 2] as $apartment) {
                    $number = $floor.'0'.$apartment;
                    $this->units["{$letter}-{$number}"] = Unit::firstOrCreate(
                        ['condominium_id' => $this->condominium->id, 'block_id' => $block->id, 'number' => $number],
                        ['floor' => (string) $floor]
                    );
                }
            }
        }
    }

    /**
     * The panel login. The password is random, shown once when the user is
     * created: the panel may be reachable through a tunnel during the test.
     */
    private function seedSyndic(): void
    {
        // A soft-deleted syndic still signs the history; no new login for it.
        $this->syndic = User::withTrashed()->where('email', self::SYNDIC_EMAIL)->first() ?? $this->createSyndic();

        $exists = Membership::withTrashed()
            ->where('user_id', $this->syndic->id)
            ->where('condominium_id', $this->condominium->id)
            ->where('role', EnumRoleUser::SYNDIC->value)
            ->exists();

        if (! $exists) {
            Membership::create([
                'user_id' => $this->syndic->id,
                'condominium_id' => $this->condominium->id,
                'role' => EnumRoleUser::SYNDIC->value,
                'is_active' => true,
                'starts_at' => now(),
                // The phone is fictitious: no WhatsApp notice per occurrence.
                'notify_new_occurrences' => false,
            ]);
        }
    }

    private function createSyndic(): User
    {
        $password = Str::password(16, symbols: false);

        $user = User::create([
            'full_name' => 'Marina Costa (síndica demo)',
            'email' => self::SYNDIC_EMAIL,
            'phone_number' => '+5511900000100',
            'password' => $password, // hashed by the model's cast
        ]);

        $this->command?->warn('Síndico de demonstração: '.self::SYNDIC_EMAIL." / senha: {$password} (anote; não é exibida de novo)");

        return $user;
    }

    /**
     * Fictitious residents, linked as the panel links them (#15). Most went
     * through the onboarding in the bot (#44, #6); two still have not.
     *
     * Someone already linked to the condominium keeps their link as the
     * panel left it (moved to another unit included). Someone removed in
     * the panel (user or link soft-deleted, or link deactivated) is not
     * brought back and gets no new items.
     */
    private function seedResidents(): void
    {
        $people = [
            ['Ana', 'Ana Ribeiro', '+5511900000101', 'A-101', MembershipRelationship::OWNER, true],
            ['Bruno', 'Bruno Carvalho', '+5511900000102', 'A-102', MembershipRelationship::TENANT, true],
            ['Camila', 'Camila Duarte', '+5511900000103', 'A-201', MembershipRelationship::OWNER, true],
            ['Daniel', 'Daniel Moreira', '+5511900000104', 'A-302', MembershipRelationship::TENANT, true],
            ['Eduarda', 'Eduarda Lima', '+5511900000105', 'A-401', MembershipRelationship::OWNER, false],
            ['Felipe', 'Felipe Rocha', '+5511900000106', 'B-101', MembershipRelationship::OWNER, true],
            ['Gabriela', 'Gabriela Nunes', '+5511900000107', 'B-202', MembershipRelationship::TENANT, true],
            ['Henrique', 'Henrique Alves', '+5511900000108', 'B-301', MembershipRelationship::OWNER, true],
            ['Isabela', 'Isabela Prado', '+5511900000109', 'B-301', MembershipRelationship::DEPENDENT, false],
            ['João', 'João Teixeira', '+5511900000110', 'B-402', MembershipRelationship::OWNER, true],
        ];

        foreach ($people as [$key, $name, $phone, $unitKey, $relationship, $onboarded]) {
            $user = User::withTrashed()->where('phone_number', $phone)->first();
            if ($user?->trashed()) {
                continue;
            }
            $user ??= User::create(['phone_number' => $phone, 'full_name' => $name]);

            $membership = Membership::withTrashed()
                ->where('user_id', $user->id)
                ->where('condominium_id', $this->condominium->id)
                ->where('role', EnumRoleUser::RESIDENT->value)
                ->orderByRaw('deleted_at IS NOT NULL, is_active DESC')
                ->first();

            if ($membership !== null) {
                if (! $membership->trashed() && $membership->is_active && $membership->unit !== null) {
                    $this->residents[$key] = ['user' => $user, 'unit' => $membership->unit];
                }

                continue;
            }

            $unit = $this->units[$unitKey];
            $joined = now()->subMonths(3);

            Membership::create([
                'user_id' => $user->id,
                'condominium_id' => $this->condominium->id,
                'unit_id' => $unit->id,
                'role' => EnumRoleUser::RESIDENT->value,
                'relationship' => $relationship->value,
                'display_name' => $name,
                'is_active' => true,
                'starts_at' => $joined,
                'unit_confirmed_at' => $onboarded ? $joined->copy()->addDay() : null,
                'privacy_notice_ack_at' => $onboarded ? $joined->copy()->addDay() : null,
                'privacy_notice_version' => $onboarded ? config('privacy.notice_version') : null,
            ]);

            $this->residents[$key] = ['user' => $user, 'unit' => $unit];
        }
    }

    /**
     * One active porter (#90): no unit, no panel login (no e-mail nor
     * password), already through the onboarding. Kept as the panel left it,
     * and not brought back once removed, like the residents.
     */
    private function seedPorter(): void
    {
        $user = User::withTrashed()->where('phone_number', self::PORTER_PHONE)->first();
        if ($user?->trashed()) {
            return;
        }
        $user ??= User::create(['phone_number' => self::PORTER_PHONE, 'full_name' => 'Rogério Souza']);

        $exists = Membership::withTrashed()
            ->where('user_id', $user->id)
            ->where('condominium_id', $this->condominium->id)
            ->where('role', EnumRoleUser::PORTER->value)
            ->exists();

        if ($exists) {
            return;
        }

        $joined = now()->subMonths(3);

        Membership::create([
            'user_id' => $user->id,
            'condominium_id' => $this->condominium->id,
            'role' => EnumRoleUser::PORTER->value,
            'display_name' => 'Rogério Souza',
            'is_active' => true,
            'starts_at' => $joined,
            'unit_confirmed_at' => $joined->copy()->addDay(),
            'privacy_notice_ack_at' => $joined->copy()->addDay(),
            'privacy_notice_version' => config('privacy.notice_version'),
        ]);
    }

    /**
     * Areas with fixed periods (#41), as a condominium rule sets them.
     */
    private function seedCommonAreas(): void
    {
        $areas = [
            'Salão de Festas' => [
                'capacity' => 60,
                'booking_rules' => [
                    'slots' => [
                        ['label' => 'Almoço', 'start' => '11:00', 'end' => '16:00'],
                        ['label' => 'Noite', 'start' => '18:00', 'end' => '23:00'],
                    ],
                    'min_advance_hours' => 48,
                    'max_advance_days' => 60,
                    'max_reservations_per_unit_per_month' => 2,
                    'requires_approval' => true,
                    'cancel_until_hours' => 48,
                    'fee' => 150.00,
                ],
            ],
            'Churrasqueira' => [
                'capacity' => 20,
                'booking_rules' => [
                    'slots' => [
                        ['label' => 'Almoço', 'start' => '11:00', 'end' => '16:00'],
                        ['label' => 'Noite', 'start' => '17:00', 'end' => '22:00'],
                    ],
                    'min_advance_hours' => 24,
                    'max_advance_days' => 30,
                    'max_reservations_per_unit_per_month' => 2,
                    'requires_approval' => false,
                    'cancel_until_hours' => 24,
                    'fee' => 80.00,
                ],
            ],
            'Quadra Poliesportiva' => [
                'capacity' => 12,
                'booking_rules' => [
                    'slots' => [
                        ['label' => 'Manhã', 'start' => '08:00', 'end' => '10:00'],
                        ['label' => 'Fim da manhã', 'start' => '10:00', 'end' => '12:00'],
                        ['label' => 'Tarde', 'start' => '14:00', 'end' => '16:00'],
                        ['label' => 'Fim da tarde', 'start' => '16:00', 'end' => '18:00'],
                        ['label' => 'Noite', 'start' => '18:00', 'end' => '20:00'],
                    ],
                    'min_advance_hours' => 2,
                    'max_advance_days' => 14,
                    'requires_approval' => false,
                    'cancel_until_hours' => 2,
                ],
            ],
        ];

        foreach ($areas as $name => $attributes) {
            $this->areas[$name] = CommonArea::firstOrCreate(
                ['condominium_id' => $this->condominium->id, 'name' => $name],
                [...$attributes, 'is_active' => true]
            );
        }
    }

    /**
     * Old occurrences with their timeline (#39), so the panel and its
     * summary (#32) have content. Each step happens at its own moment
     * (days ago, time in the condominium's zone).
     */
    private function seedOccurrences(): void
    {
        $occurrences = [
            [
                'resident' => 'Ana', 'category' => OccurrenceCategory::LEAK, 'at' => [21, '08:40'],
                'description' => 'Água pingando do teto da garagem, perto da vaga 12 do Bloco A.',
                'steps' => [
                    [21, '09:15', 'reply', 'Recebido. O zelador vai olhar ainda hoje.'],
                    [21, '09:16', 'status', OccurrenceStatus::IN_PROGRESS],
                    [20, '14:00', 'note', 'Encanador agendado para amanhã de manhã.'],
                    [19, '16:30', 'reply', 'O cano foi trocado. Pode nos avisar se voltar a pingar.'],
                    [19, '16:31', 'status', OccurrenceStatus::RESOLVED],
                    [16, '10:00', 'status', OccurrenceStatus::CLOSED],
                ],
            ],
            [
                'resident' => 'Felipe', 'category' => OccurrenceCategory::NOISE, 'at' => [18, '23:10'],
                'description' => 'Música alta no Bloco B depois das 22h, de novo neste fim de semana.',
                'steps' => [
                    [17, '09:30', 'reply', 'Vamos enviar um aviso sobre o horário de silêncio.'],
                    [17, '09:31', 'status', OccurrenceStatus::IN_PROGRESS],
                    [16, '11:00', 'reply', 'Aviso entregue à unidade. Se acontecer de novo, registre aqui.'],
                    [16, '11:01', 'status', OccurrenceStatus::RESOLVED],
                    [12, '09:00', 'status', OccurrenceStatus::CLOSED],
                ],
            ],
            [
                'resident' => 'Bruno', 'category' => OccurrenceCategory::MAINTENANCE, 'at' => [15, '07:50'],
                'description' => 'Lâmpada do corredor do 1º andar do Bloco A queimada.',
                'steps' => [
                    [14, '08:30', 'status', OccurrenceStatus::IN_PROGRESS],
                    [14, '10:20', 'reply', 'Lâmpada trocada hoje pela manhã.'],
                    [14, '10:21', 'status', OccurrenceStatus::RESOLVED],
                ],
            ],
            [
                'resident' => 'Camila', 'category' => OccurrenceCategory::LEAK, 'at' => [15, '08:05'],
                'description' => 'Vazamento no teto da garagem do Bloco A, perto das vagas.',
                'steps' => [
                    [15, '09:00', 'status', OccurrenceStatus::CLOSED, OccurrenceCloseReason::DUPLICATE],
                ],
            ],
            [
                'resident' => 'Gabriela', 'category' => OccurrenceCategory::COMMON_AREAS, 'at' => [10, '18:30'],
                'description' => 'Rede da quadra rasgada, não dá para jogar vôlei.',
                'steps' => [
                    [9, '08:45', 'reply', 'Pedimos o orçamento de uma rede nova.'],
                    [9, '08:46', 'status', OccurrenceStatus::IN_PROGRESS],
                    [6, '19:00', 'info', 'Alguma previsão? Queria usar no sábado.'],
                    [5, '09:10', 'reply', 'A rede chega na próxima semana.'],
                ],
            ],
            [
                'resident' => 'Henrique', 'category' => OccurrenceCategory::SECURITY, 'at' => [6, '21:15'],
                'description' => 'Portão da garagem do Bloco B demora para fechar e fica aberto.',
                'steps' => [
                    [6, '21:40', 'reply', 'Obrigado pelo aviso. O porteiro vai acompanhar o portão hoje.'],
                    [6, '21:41', 'status', OccurrenceStatus::IN_PROGRESS],
                    [5, '10:00', 'note', 'Técnico do portão vem na quinta.'],
                ],
            ],
            [
                'resident' => 'Daniel', 'category' => OccurrenceCategory::CLEANING, 'at' => [2, '10:20'],
                'description' => 'Lixo acumulado ao lado das lixeiras do Bloco A desde ontem.',
                'steps' => [],
            ],
            [
                'resident' => 'João', 'category' => OccurrenceCategory::MAINTENANCE, 'at' => [0, '08:30'],
                'description' => 'Elevador do Bloco B parando entre o 2º e o 3º andar.',
                'steps' => [],
            ],
        ];

        $service = app(OccurrenceService::class);

        foreach ($occurrences as $data) {
            $resident = $this->residents[$data['resident']] ?? null;

            $exists = Occurrence::withTrashed()
                ->where('condominium_id', $this->condominium->id)
                ->where('description', $data['description'])
                ->exists();
            if ($exists || $resident === null) {
                continue;
            }

            $this->at(...$data['at']);
            $occurrence = Occurrence::create([
                'condominium_id' => $this->condominium->id,
                'user_id' => $resident['user']->id,
                'unit_id' => $resident['unit']->id,
                'category' => $data['category'],
                'channel' => 'whatsapp',
                'description' => $data['description'],
                'status' => OccurrenceStatus::OPEN->value,
            ]);

            foreach ($data['steps'] as $step) {
                [$daysAgo, $time, $kind, $value] = $step;
                $this->at($daysAgo, $time);

                match ($kind) {
                    'status' => $service->transition($occurrence, $value, $this->syndic, $step[4] ?? null),
                    'reply' => $this->publicReply($occurrence, $value),
                    'note' => $this->event($occurrence, OccurrenceEventType::INTERNAL_NOTE, OccurrenceActor::SYNDIC, $this->syndic->id, $value),
                    'info' => $this->event($occurrence, OccurrenceEventType::RESIDENT_INFO, OccurrenceActor::RESIDENT, $occurrence->user_id, $value),
                };
            }
        }

        Carbon::setTestNow($this->now);
    }

    /**
     * As OccurrenceService::addPublicReply(), without the message to the
     * resident: these people are fictitious.
     */
    private function publicReply(Occurrence $occurrence, string $body): void
    {
        $occurrence->update([
            'admin_response' => $body,
            'responded_at' => now(),
            'first_response_at' => $occurrence->first_response_at ?? now(),
        ]);

        $this->event($occurrence, OccurrenceEventType::PUBLIC_REPLY, OccurrenceActor::SYNDIC, $this->syndic->id, $body);
    }

    private function event(Occurrence $occurrence, OccurrenceEventType $type, OccurrenceActor $actor, ?string $actorId, string $body): void
    {
        $occurrence->events()->create([
            'condominium_id' => $occurrence->condominium_id,
            'type' => $type,
            'actor_type' => $actor,
            'actor_user_id' => $actorId,
            'body' => $body,
        ]);
    }

    /**
     * Reservations in every status of the lifecycle (#42): past ones that
     * were completed, denied, canceled or expired, and future ones pending
     * (the approval queue) or confirmed. Each one in a slot of its area.
     *
     * The past ones are created once. The future ones are "live": each is
     * created again, with dates counted from this run, when no copy of it
     * is still in its status and ahead (the scheduler expires a pending
     * request after 48h and completes a confirmed one when it ends; the
     * syndic may decide one in the panel).
     */
    private function seedReservations(): void
    {
        $reservations = [
            // [area, slot, day (negative: past), resident, requested days ago, status, notes, decision]
            ['Salão de Festas', 'Noite', -20, 'Camila', 30, ReservationStatus::COMPLETED, 'Aniversário da minha filha, umas 40 pessoas.', ['confirmed', 28]],
            ['Churrasqueira', 'Almoço', -12, 'Felipe', 16, ReservationStatus::COMPLETED, 'Almoço de família no domingo.', null],
            ['Salão de Festas', 'Noite', -8, 'Bruno', 14, ReservationStatus::DENIED, 'Confraternização da empresa.', ['denied', 13, 'Nesta data o salão estará em manutenção.']],
            ['Quadra Poliesportiva', 'Noite', -5, 'Gabriela', 7, ReservationStatus::CANCELED, 'Futebol com os amigos.', ['canceled', 6, 'Vou viajar.']],
            ['Salão de Festas', 'Almoço', -3, 'Daniel', 10, ReservationStatus::EXPIRED, 'Chá de bebê.', null],
            ['Quadra Poliesportiva', 'Noite', 2, 'Henrique', 1, ReservationStatus::CONFIRMED, 'Vôlei com os vizinhos.', null],
            ['Churrasqueira', 'Noite', 4, 'Ana', 3, ReservationStatus::CONFIRMED, 'Churrasco de aniversário.', null],
            // Requested "now": the full 48h before the scheduler expires them.
            ['Salão de Festas', 'Noite', 6, 'João', 0, ReservationStatus::PENDING, 'Festa de 15 anos, cerca de 50 convidados.', null],
            ['Salão de Festas', 'Almoço', 13, 'Felipe', 0, ReservationStatus::PENDING, 'Almoço de confraternização da família.', null],
        ];

        foreach ($reservations as [$areaName, $slotLabel, $day, $residentKey, $requestedDaysAgo, $status, $notes, $decision]) {
            $area = $this->areas[$areaName];
            $resident = $this->residents[$residentKey] ?? null;
            $live = $day > 0;

            $exists = Reservation::withTrashed()
                ->where('condominium_id', $this->condominium->id)
                ->where('common_area_id', $area->id)
                ->where('notes', $notes)
                ->when($live, fn ($query) => $query
                    ->withoutTrashed()
                    ->where('status', $status->value)
                    ->where('start_time', '>', $this->now))
                ->exists();
            if ($exists || $resident === null) {
                continue;
            }

            $slot = collect($area->booking_rules['slots'])->firstWhere('label', $slotLabel);
            $period = $live ? $this->freePeriod($area, $slot, $day) : $this->period($slot, $day);
            if ($period === null) {
                continue;
            }
            [$start, $end] = $period;

            // Requested "now" is the moment of the run, not 20:00 of today, up
            // to 4h before it: that would shorten the 48h (#106).
            $requestedDaysAgo === 0 ? Carbon::setTestNow($this->now) : $this->at($requestedDaysAgo, '20:00');
            $autoConfirmed = ! ($area->booking_rules['requires_approval'] ?? false);
            $reservation = Reservation::create([
                'condominium_id' => $this->condominium->id,
                'user_id' => $resident['user']->id,
                'unit_id' => $resident['unit']->id,
                'common_area_id' => $area->id,
                'start_time' => $start,
                'end_time' => $end,
                'status' => ($autoConfirmed ? ReservationStatus::CONFIRMED : ReservationStatus::PENDING)->value,
                'notes' => $notes,
            ]);

            [$kind, $decidedDaysAgo, $reason] = array_pad($decision ?? [], 3, null);

            match ($kind) {
                'confirmed', 'denied' => $this->decide($reservation, $decidedDaysAgo, $kind, $reason),
                'canceled' => $this->cancel($reservation, $decidedDaysAgo, $reason),
                default => null,
            };

            // The end of the lifecycle, as the scheduled commands leave it.
            if (in_array($status, [ReservationStatus::COMPLETED, ReservationStatus::EXPIRED], true)) {
                Carbon::setTestNow($status === ReservationStatus::COMPLETED ? $end : $start);
                $reservation->update(['status' => $status->value]);
            }
        }

        Carbon::setTestNow($this->now);
    }

    /**
     * The slot on the day counted from this run, in the condominium's zone.
     *
     * @param  array{start: string, end: string}  $slot
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function period(array $slot, int $day): array
    {
        $date = $this->now->setTimezone(self::TIMEZONE)->startOfDay()->addDays($day)->format('Y-m-d');

        return [
            CarbonImmutable::parse("{$date} {$slot['start']}", self::TIMEZONE)->utc(),
            CarbonImmutable::parse("{$date} {$slot['end']}", self::TIMEZONE)->utc(),
        ];
    }

    /**
     * The slot on the wanted day or, when someone (a participant, say)
     * already holds it, on the next free day in the following week.
     *
     * @param  array{start: string, end: string}  $slot
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    private function freePeriod(CommonArea $area, array $slot, int $day): ?array
    {
        foreach (range($day, $day + 7) as $candidate) {
            [$start, $end] = $this->period($slot, $candidate);

            $taken = Reservation::query()
                ->where('common_area_id', $area->id)
                ->whereIn('status', ReservationStatus::values(ReservationStatus::holding()))
                ->where('start_time', '<', $end)
                ->where('end_time', '>', $start)
                ->exists();

            if (! $taken) {
                return [$start, $end];
            }
        }

        return null;
    }

    private function decide(Reservation $reservation, int $daysAgo, string $status, ?string $reason): void
    {
        $this->at($daysAgo, '09:30');
        $reservation->update([
            'status' => $status,
            'decided_at' => now(),
            'decided_by' => $this->syndic->id,
            'decision_reason' => $reason,
        ]);
    }

    private function cancel(Reservation $reservation, int $daysAgo, ?string $reason): void
    {
        $this->at($daysAgo, '12:00');
        $reservation->update([
            'status' => ReservationStatus::CANCELED->value,
            'canceled_at' => now(),
            'canceled_by' => $reservation->user_id,
            'cancel_reason' => $reason,
        ]);
    }

    /**
     * Move the clock to a moment of the history, never past the real now:
     * created_at, the timeline and the status stamps follow it.
     */
    private function at(int $daysAgo, string $time): void
    {
        $moment = $this->now->setTimezone(self::TIMEZONE)->subDays($daysAgo)->setTimeFromTimeString($time);

        Carbon::setTestNow($moment->gt($this->now) ? $this->now->subMinutes(5) : $moment);
    }
}
