<?php

use App\Models\Bill;
use App\Models\Block;
use App\Models\CommonArea;
use App\Models\Concerns\BelongsToCondominium;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Occurrence;
use App\Models\Reservation;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
| #45: the condominium of a panel request lives in the TenantContext, set
| by CheckMembership; models with BelongsToCondominium filter by it.
*/

beforeEach(function () {
    $this->condoA = Condominium::factory()->create();
    $this->condoB = Condominium::factory()->create();
});

test('queries are limited to the condominium of the context, and not without one', function () {
    $own = Block::factory()->create(['condominium_id' => $this->condoA->id]);
    $foreign = Block::factory()->create(['condominium_id' => $this->condoB->id]);
    $tenant = app(TenantContext::class);

    expect(Block::query()->count())->toBe(2);

    $tenant->set(new Membership(['condominium_id' => $this->condoA->id]));

    expect(Block::query()->pluck('id')->all())->toBe([$own->id])
        ->and(Block::find($foreign->id))->toBeNull()
        ->and(Block::withoutGlobalScope(Block::SCOPE)->count())->toBe(2);

    $tenant->clear();

    expect(Block::query()->count())->toBe(2);
});

test('a new record takes the condominium of the context when none is given', function () {
    app(TenantContext::class)->set(new Membership(['condominium_id' => $this->condoA->id]));

    $block = Block::create(['name' => 'Bloco C']);
    $given = Block::create(['name' => 'Bloco D', 'condominium_id' => $this->condoB->id]);

    expect($block->condominium_id)->toBe($this->condoA->id)
        ->and($given->condominium_id)->toBe($this->condoB->id);
});

test('the context is cleared after the panel request', function () {
    actingAsSyndic($this->condoA)->getJson('/api/v1/blocks')->assertOk();

    expect(app(TenantContext::class)->has())->toBeFalse();

    // A failed request clears it too.
    actingAsSyndic($this->condoA)->getJson('/api/v1/blocks/'.Str::uuid())->assertNotFound();

    expect(app(TenantContext::class)->has())->toBeFalse();
});

test('the request does not carry the membership as input any more', function () {
    $user = User::factory()->create();
    Membership::factory()->syndic()->create(['user_id' => $user->id, 'condominium_id' => $this->condoA->id]);

    // current_membership in the query string is just an unknown filter.
    actingAsJwt($user, ['X-Condo-Id' => $this->condoA->id])
        ->getJson('/api/v1/blocks?current_membership=x')
        ->assertOk();
});

test('a super admin enters an existing condominium without a link', function () {
    Block::factory()->create(['condominium_id' => $this->condoA->id]);
    Block::factory()->create(['condominium_id' => $this->condoB->id]);

    actingAsJwt(User::factory()->superAdmin()->create(), ['X-Condo-Id' => $this->condoA->id])
        ->getJson('/api/v1/blocks')
        ->assertOk()
        ->assertJsonPath('meta.total', 1);
});

test('a super admin cannot enter a condominium that does not exist', function () {
    actingAsJwt(User::factory()->superAdmin()->create(), ['X-Condo-Id' => (string) Str::uuid()])
        ->getJson('/api/v1/blocks')
        ->assertForbidden()
        ->assertJsonPath('code', 'MEMBERSHIP_INVALID');
});

test('every model of one condominium uses BelongsToCondominium', function () {
    // Outside on purpose: the links are how a user reaches a condominium and
    // some checks look at other condominiums (Membership filters its route
    // binding instead); bot conversations, telemetry labels and timeline
    // events are read by the bot, the console or through their occurrence.
    $outside = [
        Membership::class,
        App\Models\BotConversation::class,
        App\Models\TelemetrySessionLabel::class,
        App\Models\OccurrenceEvent::class,
    ];

    $scoped = collect(glob(app_path('Models/*.php')))
        ->map(fn (string $file) => 'App\\Models\\'.basename($file, '.php'))
        ->filter(fn (string $class) => is_subclass_of($class, Illuminate\Database\Eloquent\Model::class))
        ->reject(fn (string $class) => in_array($class, $outside, true))
        ->filter(fn (string $class) => Schema::hasColumn((new $class)->getTable(), 'condominium_id'))
        ->values();

    expect($scoped->sort()->values()->all())->toBe(collect([
        Bill::class, Block::class, CommonArea::class, MessageLog::class,
        Occurrence::class, Reservation::class, Unit::class, WhatsappInstance::class,
        App\Models\Announcement::class,
    ])->sort()->values()->all());

    foreach ($scoped as $class) {
        expect(class_uses_recursive($class))->toContain(BelongsToCondominium::class);
    }
});
