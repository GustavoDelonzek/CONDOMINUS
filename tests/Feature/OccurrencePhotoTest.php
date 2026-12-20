<?php

use App\Bot\BotState;
use App\Enums\OccurrenceActor;
use App\Enums\OccurrenceEventType;
use App\Http\Services\OccurrenceService;
use App\Jobs\StoreOccurrenceMedia;
use App\Models\BotConversation;
use App\Models\Condominium;
use App\Models\Membership;
use App\Models\Occurrence;
use App\Models\OccurrenceEvent;
use App\Models\OccurrenceMedia;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\EvolutionApiProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImageFixtures;

/*
|--------------------------------------------------------------------------
| Photo of the occurrence (#11)
|--------------------------------------------------------------------------
*/

const FABIO_JID = '5541977776666@s.whatsapp.net';

beforeEach(function () {
    Storage::fake(OccurrenceMedia::DISK);
    $this->condo = Condominium::factory()->create();
    $this->unit = Unit::factory()->create(['condominium_id' => $this->condo->id]);
    $this->fabio = User::factory()->create(['phone_number' => '+5541977776666']);
    Membership::factory()->resident()->create([
        'user_id' => $this->fabio->id,
        'condominium_id' => $this->condo->id,
        'unit_id' => $this->unit->id,
    ]);
    WhatsappInstance::create([
        'condominium_id' => $this->condo->id,
        'instance_id' => 'condo-inst',
        'instance_token' => 'token',
        'status' => 'connected',
    ]);
    $this->whatsapp = fakeWhatsApp();
});

/** Send the texts in order and return only the replies to them. */
function fabioSays(string ...$texts): array
{
    $before = count(test()->whatsapp->texts());
    foreach ($texts as $text) {
        sendFromWhatsApp(FABIO_JID, $text, test()->condo, test()->whatsapp);
    }

    return array_slice(test()->whatsapp->texts(), $before);
}

function fabioSendsPhoto(string $messageId, string $caption = ''): array
{
    $before = count(test()->whatsapp->texts());
    sendFromWhatsApp(FABIO_JID, $caption, test()->condo, test()->whatsapp, 'image', $messageId);

    return array_slice(test()->whatsapp->texts(), $before);
}

function storedFiles(): array
{
    return Storage::disk(OccurrenceMedia::DISK)->allFiles();
}

describe('bot', function () {
    it('asks for a photo after the description', function () {
        $replies = fabioSays('oi', '1', 'Vazamento', 'Água no teto');

        expect(end($replies))->toBe("Se quiser, envie *uma foto* do problema.\nSe não tiver foto, digite *pular*.")
            ->and(BotConversation::sole()->state)->toBe(BotState::OCCURRENCE_PHOTO);
    });

    it('stores the photo without its metadata and records it in the timeline', function () {
        $this->whatsapp->withMedia('MSG-PHOTO', ImageFixtures::jpeg());
        fabioSays('oi', '1', 'Vazamento', 'Água no teto');

        expect(fabioSendsPhoto('MSG-PHOTO', 'mancha no teto do banheiro')[0])
            ->toContain('Confira sua ocorrência')->toContain('Foto: 1 anexada');

        $replies = fabioSays('1');
        $occurrence = Occurrence::sole();
        $media = OccurrenceMedia::sole();

        expect($replies[0])->toContain('*Protocolo:* OC-1')->toContain('Status: Aberta')
            ->and($this->whatsapp->downloads)->toBe([['instance' => 'condo-inst', 'message_id' => 'MSG-PHOTO']])
            ->and($media)
            ->occurrence_id->toBe($occurrence->id)
            ->media_type->toBe('image')
            ->mime_type->toBe('image/jpeg')
            ->provider_message_id->toBe('MSG-PHOTO')
            ->path->toStartWith("condos/{$this->condo->id}/occurrences/{$occurrence->id}/")
            ->path->toEndWith('.jpg');

        $stored = Storage::disk(OccurrenceMedia::DISK)->get($media->path);
        expect($stored)->not->toContain(ImageFixtures::GPS)->toStartWith("\xFF\xD8")
            ->and($media->size_bytes)->toBe(strlen($stored));

        $event = $occurrence->events()->where('type', OccurrenceEventType::ATTACHMENT_ADDED)->sole();
        expect($event)
            ->actor_type->value->toBe('resident')
            ->actor_user_id->toBe($this->fabio->id)
            ->body->toBe('mancha no teto do banheiro')
            ->and($event->payload)->toMatchArray(['media_id' => $media->id, 'mime_type' => 'image/jpeg']);
    });

    it('registers without a photo on "pular"', function () {
        $replies = fabioSays('oi', '1', 'Vazamento', 'Água no teto', 'Pular');

        expect($replies[4])->toContain('Foto: não enviada');

        fabioSays('1');

        expect(Occurrence::count())->toBe(1)
            ->and(OccurrenceMedia::count())->toBe(0)
            ->and($this->whatsapp->downloads)->toBe([]);
    });

    it('asks again on any other text at the photo step, registering nothing', function () {
        fabioSays('oi', '1', 'Vazamento', 'Água no teto');

        expect(fabioSays('acho que sim')[0])->toBe('Envie uma foto do problema ou digite *pular* para seguir sem foto.')
            ->and(BotConversation::sole())
            ->state->toBe(BotState::OCCURRENCE_PHOTO)
            ->invalid_input_count->toBe(1)
            ->and(Occurrence::count())->toBe(0);
    });

    it('asks again for a photo that came without a message id', function () {
        fabioSays('oi', '1', 'Vazamento', 'Água no teto');

        expect(fabioSendsPhotoWithoutId()[0])->toContain('Não consegui receber a foto')
            ->and(BotConversation::sole()->state)->toBe(BotState::OCCURRENCE_PHOTO);
    });

    it('keeps one photo: a new one sent after "voltar" replaces it', function () {
        $this->whatsapp->withMedia('MSG-2', ImageFixtures::png(), 'image/png');
        fabioSays('oi', '1', 'Vazamento', 'Água no teto');
        fabioSendsPhoto('MSG-1');

        expect(fabioSays('voltar')[0])->toContain('envie *uma foto*');

        fabioSendsPhoto('MSG-2');
        fabioSays('1');

        expect(OccurrenceMedia::sole())
            ->provider_message_id->toBe('MSG-2')
            ->mime_type->toBe('image/png')
            ->and($this->whatsapp->downloads)->toHaveCount(1);
    });

    it('keeps the first photo of an album and explains, without counting the rest as invalid', function () {
        $this->whatsapp->withMedia('MSG-1', ImageFixtures::jpeg());
        fabioSays('oi', '1', 'Vazamento', 'Água no teto');
        fabioSendsPhoto('MSG-1');

        expect(fabioSendsPhoto('MSG-2'))->toBe(["Só consigo guardar 1 foto por ocorrência. Para trocar a foto, digite *voltar*.\nResponda *1* para confirmar ou *2* para cancelar."])
            ->and(BotConversation::sole())
            ->state->toBe(BotState::OCCURRENCE_CONFIRM)
            ->invalid_input_count->toBe(0);

        fabioSays('1');

        expect(OccurrenceMedia::sole()->provider_message_id)->toBe('MSG-1');
    });

    it('drops the photo on "voltar" and "pular"', function () {
        fabioSays('oi', '1', 'Vazamento', 'Água no teto');
        fabioSendsPhoto('MSG-1');
        fabioSays('voltar', 'pular', '1');

        expect(OccurrenceMedia::count())->toBe(0)
            ->and($this->whatsapp->downloads)->toBe([]);
    });
});

function fabioSendsPhotoWithoutId(): array
{
    $before = count(test()->whatsapp->texts());
    sendFromWhatsApp(FABIO_JID, '', test()->condo, test()->whatsapp, 'image');

    return array_slice(test()->whatsapp->texts(), $before);
}

function runStore(string $messageId = 'MSG-1'): void
{
    (new StoreOccurrenceMedia(test()->occurrence->id, $messageId))->handle(test()->whatsapp, app(OccurrenceService::class));
}

describe('storing job', function () {
    beforeEach(function () {
        $this->occurrence = Occurrence::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->fabio->id,
        ]);
    });

    it('accepts PNG and WebP too', function (string $bytes, string $mime, string $extension) {
        $this->whatsapp->withMedia('MSG-1', $bytes, 'application/octet-stream');

        runStore();

        expect(OccurrenceMedia::sole())->mime_type->toBe($mime)->path->toEndWith(".{$extension}")
            ->and(Storage::disk(OccurrenceMedia::DISK)->get(OccurrenceMedia::sole()->path))->not->toContain(ImageFixtures::GPS);
    })->with([
        'png' => [fn () => ImageFixtures::png(), 'image/png', 'png'],
        'webp' => [fn () => ImageFixtures::webp(), 'image/webp', 'webp'],
    ]);

    it('drops a file that is not an accepted image, by its bytes', function (string $bytes) {
        Log::spy();
        // The provider's claim does not count.
        $this->whatsapp->withMedia('MSG-1', $bytes, 'image/jpeg');

        runStore();

        expect(OccurrenceMedia::count())->toBe(0)
            ->and(storedFiles())->toBe([])
            ->and($this->occurrence->events()->where('type', OccurrenceEventType::ATTACHMENT_ADDED)->exists())->toBeFalse();
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => $message === 'Occurrence photo not stored')->once();
    })->with([
        'pdf' => ['%PDF-1.4 fake document'],
        'gif' => ["GIF89a\x01\x00\x01\x00\x00\x00\x00;"],
        'svg' => ['<svg xmlns="http://www.w3.org/2000/svg"></svg>'],
    ]);

    it('drops an image larger than 5 MB', function () {
        $this->whatsapp->withMedia('MSG-1', ImageFixtures::jpeg().str_repeat("\0", StoreOccurrenceMedia::MAX_BYTES));

        runStore();

        expect(OccurrenceMedia::count())->toBe(0)->and(storedFiles())->toBe([]);
    });

    it('throws on a failed download, for the queue to retry, and stores nothing', function () {
        $this->whatsapp->withMedia('MSG-1', ImageFixtures::jpeg())->failNextDownload();

        expect(fn () => runStore())->toThrow(RuntimeException::class);
        expect(OccurrenceMedia::count())->toBe(0)->and(storedFiles())->toBe([]);

        runStore();

        expect(OccurrenceMedia::count())->toBe(1)->and(storedFiles())->toHaveCount(1);
    });

    it('stores the photo once when the job runs again', function () {
        $this->whatsapp->withMedia('MSG-1', ImageFixtures::jpeg());

        runStore();
        runStore();

        expect(OccurrenceMedia::count())->toBe(1)
            ->and(storedFiles())->toHaveCount(1)
            ->and(OccurrenceEvent::where('type', OccurrenceEventType::ATTACHMENT_ADDED)->count())->toBe(1)
            ->and($this->whatsapp->downloads)->toHaveCount(1);
    });

    it('gives up when the condominium has no WhatsApp instance', function () {
        WhatsappInstance::query()->delete();
        $this->whatsapp->withMedia('MSG-1', ImageFixtures::jpeg());

        runStore();

        expect(OccurrenceMedia::count())->toBe(0)->and($this->whatsapp->downloads)->toBe([]);
    });
});

function failureNotes()
{
    return test()->occurrence->events()->where('type', OccurrenceEventType::INTERNAL_NOTE)->get();
}

describe('photo not stored (#69)', function () {
    beforeEach(function () {
        $this->occurrence = Occurrence::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->fabio->id,
        ]);
    });

    it('leaves an internal system note with the reason when the file is dropped', function (Closure $arrange, string $failure, string $reason) {
        $arrange();

        runStore();

        $note = failureNotes()->sole();
        expect(OccurrenceMedia::count())->toBe(0)
            ->and($note->actor_type)->toBe(OccurrenceActor::SYSTEM)
            ->and($note->actor_user_id)->toBeNull()
            ->and($note->body)->toBe("Foto enviada pelo morador não pôde ser salva: {$reason}.")
            ->and($note->payload)->toBe(['media_failure' => $failure, 'provider_message_id' => 'MSG-1']);
    })->with([
        'not an image' => [fn () => test()->whatsapp->withMedia('MSG-1', '%PDF-1.4 fake document', 'image/jpeg'), 'not_accepted', 'formato não aceito (só JPEG, PNG ou WebP)'],
        'too large' => [fn () => test()->whatsapp->withMedia('MSG-1', ImageFixtures::jpeg().str_repeat("\0", StoreOccurrenceMedia::MAX_BYTES)), 'too_large', 'arquivo vazio ou maior que 5 MB'],
        'empty' => [fn () => test()->whatsapp->withMedia('MSG-1', ''), 'too_large', 'arquivo vazio ou maior que 5 MB'],
        'no instance' => [fn () => WhatsappInstance::query()->delete(), 'no_instance', 'o condomínio está sem WhatsApp conectado'],
        'corrupt image' => [fn () => test()->whatsapp->withMedia('MSG-1', "\xFF\xD8\xFF\xE0corrupt body"), 'unreadable', 'a imagem não pôde ser lida'],
    ]);

    it('leaves the note once when the job runs again after a drop', function () {
        $this->whatsapp->withMedia('MSG-1', '%PDF-1.4 fake document');

        runStore();
        runStore();
        (new StoreOccurrenceMedia($this->occurrence->id, 'MSG-1'))->failed(null);

        expect(failureNotes())->toHaveCount(1);
    });

    it('notes each dropped photo of the occurrence', function () {
        $this->whatsapp->withMedia('MSG-1', '%PDF-1.4 fake document')->withMedia('MSG-2', '%PDF-1.4 fake document');

        runStore('MSG-1');
        runStore('MSG-2');

        expect(failureNotes()->pluck('payload.provider_message_id')->all())->toEqualCanonicalizing(['MSG-1', 'MSG-2']);
    });

    it('leaves the note once the retries are over', function () {
        Log::spy();

        (new StoreOccurrenceMedia($this->occurrence->id, 'MSG-1'))->failed(new RuntimeException('Download failed: secret detail'));

        $note = failureNotes()->sole();
        expect($note->actor_type)->toBe(OccurrenceActor::SYSTEM)
            ->and($note->body)->toBe('Foto enviada pelo morador não pôde ser salva: não foi possível baixar ou salvar o arquivo.')
            ->and($note->payload)->toBe(['media_failure' => 'download_failed', 'provider_message_id' => 'MSG-1'])
            ->and($note->body)->not->toContain('secret');
        Log::shouldHaveReceived('error')->withArgs(fn ($message) => $message === 'Occurrence photo not stored after retries')->once();
    });

    it('leaves no note when the photo is stored, nor after retries of a stored photo', function () {
        $this->whatsapp->withMedia('MSG-1', ImageFixtures::jpeg());

        runStore();
        (new StoreOccurrenceMedia($this->occurrence->id, 'MSG-1'))->failed(null);

        expect(OccurrenceMedia::count())->toBe(1)->and(failureNotes())->toHaveCount(0);
    });

    it('does not fail when the occurrence is gone', function () {
        $id = $this->occurrence->id;
        $this->occurrence->delete();

        (new StoreOccurrenceMedia($id, 'MSG-1'))->failed(null);

        expect(OccurrenceEvent::where('type', OccurrenceEventType::INTERNAL_NOTE)->count())->toBe(0);
    });

    it('shows the note to the syndic as internal, never to the resident', function () {
        $this->whatsapp->withMedia('MSG-1', '%PDF-1.4 fake document');
        runStore();

        actingAsSyndic($this->condo)->getJson("/api/v1/occurrences/{$this->occurrence->id}/events")
            ->assertOk()
            ->assertJsonFragment([
                'type' => 'internal_note',
                'visibility' => 'internal',
                'actor_type' => 'system',
                'body' => 'Foto enviada pelo morador não pôde ser salva: formato não aceito (só JPEG, PNG ou WebP).',
            ]);
        expect(OccurrenceEventType::INTERNAL_NOTE->isVisibleToResident())->toBeFalse();
    });
});

describe('panel', function () {
    beforeEach(function () {
        $this->occurrence = Occurrence::factory()->create([
            'condominium_id' => $this->condo->id,
            'user_id' => $this->fabio->id,
        ]);
        $this->whatsapp->withMedia('MSG-1', ImageFixtures::jpeg());
        (new StoreOccurrenceMedia($this->occurrence->id, 'MSG-1'))->handle($this->whatsapp, app(OccurrenceService::class));
        $this->media = OccurrenceMedia::sole();
        $this->mediaUri = "/api/v1/occurrences/{$this->occurrence->id}/media/{$this->media->id}";
    });

    it('lets the syndic fetch the photo, served as an image only', function () {
        $response = actingAsSyndic($this->condo)->get($this->mediaUri);

        $response->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        expect($response->streamedContent())->toBe(Storage::disk(OccurrenceMedia::DISK)->get($this->media->path))
            ->not->toContain(ImageFixtures::GPS);
    });

    it('lists the photo with the address of the authenticated route', function () {
        actingAsSyndic($this->condo)->getJson('/api/v1/occurrences')
            ->assertOk()
            ->assertJsonPath('data.0.occurrence_media.0.id', $this->media->id)
            ->assertJsonPath('data.0.occurrence_media.0.mime_type', 'image/jpeg')
            ->assertJsonPath('data.0.occurrence_media.0.media_url', url($this->mediaUri));
    });

    it('answers 404 for a photo of another occurrence of the same condominium', function () {
        $other = Occurrence::factory()->create(['condominium_id' => $this->condo->id]);

        actingAsSyndic($this->condo)->get("/api/v1/occurrences/{$other->id}/media/{$this->media->id}")->assertNotFound();
        actingAsSyndic($this->condo)->get("/api/v1/occurrences/{$this->occurrence->id}/media/not-a-uuid")->assertNotFound();
    });

    it('answers 404 when the file is gone', function () {
        Storage::disk(OccurrenceMedia::DISK)->delete($this->media->path);

        actingAsSyndic($this->condo)->get($this->mediaUri)->assertNotFound();
    });

    it('refuses the syndic of another condominium', function () {
        $otherCondo = Condominium::factory()->create();

        actingAsSyndic($otherCondo)->get($this->mediaUri)->assertNotFound(); // #45
        actingAsJwt(User::factory()->create(), ['X-Condo-Id' => $this->condo->id])->get($this->mediaUri)->assertForbidden();
    });

    it('refuses the resident', function () {
        actingAsJwt($this->fabio, ['X-Condo-Id' => $this->condo->id])->get($this->mediaUri)->assertForbidden();
    });

    it('refuses a request without a token', function () {
        $this->withHeaders(['X-Condo-Id' => $this->condo->id])->getJson($this->mediaUri)->assertUnauthorized();
    });

    it('is not on the public disk', function () {
        expect(Storage::disk('public')->exists($this->media->path))->toBeFalse()
            ->and(config('filesystems.disks.'.OccurrenceMedia::DISK.'.root'))->toBe(storage_path('app/private'));
    });
});

describe('Evolution provider', function () {
    beforeEach(function () {
        config(['whatsapp.evolution.url' => 'http://evolution.test', 'whatsapp.evolution.key' => 'key']);
    });

    it('downloads the media through getBase64FromMediaMessage', function () {
        Http::fake(['*' => Http::response([
            'mediaType' => 'imageMessage',
            'fileName' => 'MSG-1.jpeg',
            'mimetype' => 'image/jpeg',
            'base64' => base64_encode(ImageFixtures::jpeg()),
        ], 201)]);

        $file = (new EvolutionApiProvider)->downloadMedia('condo-inst', 'MSG-1');

        expect($file->contents)->toBe(ImageFixtures::jpeg())
            ->and($file->mimetype)->toBe('image/jpeg');
        Http::assertSent(fn (Request $request) => $request->url() === 'http://evolution.test/chat/getBase64FromMediaMessage/condo-inst'
            && $request['message'] === ['key' => ['id' => 'MSG-1']]
            && $request['convertToMp4'] === false
            && $request->header('apikey') === ['key']);
    });

    it('throws when Evolution fails or sends no media', function (int $status, array $body, string $exception) {
        Http::fake(['*' => Http::response($body, $status)]);

        expect(fn () => (new EvolutionApiProvider)->downloadMedia('condo-inst', 'MSG-1'))->toThrow($exception);
    })->with([
        'error status' => [400, ['message' => 'Message not found'], RequestException::class],
        'no base64' => [201, ['mimetype' => 'image/jpeg'], RuntimeException::class],
        'invalid base64' => [201, ['base64' => '***'], RuntimeException::class],
    ]);

    it('hands an image message to the bot with its id and caption', function () {
        $data = (new EvolutionApiProvider)->extractPayloadData([
            'event' => 'messages.upsert',
            'data' => [
                'key' => ['remoteJid' => FABIO_JID, 'fromMe' => false, 'id' => 'MSG-1'],
                'message' => ['imageMessage' => ['mimetype' => 'image/jpeg', 'caption' => 'olha', 'url' => 'https://mmg.whatsapp.net/x.enc']],
            ],
        ]);

        expect($data)->toMatchArray(['type' => 'image', 'text' => 'olha', 'message_id' => 'MSG-1']);
    });
});

it('seeds the demo photos on the private disk', function () {
    // The seeder hashes with PHP's default bcrypt cost, not the tests' one.
    config(['hashing.bcrypt.rounds' => password_get_info(password_hash('x', PASSWORD_DEFAULT))['options']['cost']]);
    app('hash')->forgetDrivers();
    $this->seed();

    $media = OccurrenceMedia::all();

    expect($media)->toHaveCount(3)
        ->and($media->every(fn (OccurrenceMedia $item) => Storage::disk(OccurrenceMedia::DISK)->exists($item->path)
            && $item->mime_type === 'image/png'))->toBeTrue();
});
