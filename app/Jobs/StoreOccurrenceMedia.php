<?php

namespace App\Jobs;

use App\Contracts\WhatsAppProviderInterface;
use App\Enums\OccurrenceEventType;
use App\Http\Services\OccurrenceService;
use App\Models\Occurrence;
use App\Models\OccurrenceMedia;
use App\Models\WhatsappInstance;
use App\Support\ImageMetadata;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Stores the photo the resident sent with an occurrence (#11): downloads
 * it from the provider, accepts only a JPEG, PNG or WebP image of up to
 * MAX_BYTES, removes its metadata (EXIF carries the GPS position), saves
 * it on the private disk and records it in the timeline.
 *
 * Runs apart from the bot so a slow download does not hold the
 * conversation. A failed download is retried; a file that is not an
 * accepted image is dropped at once (retrying would not change it).
 * Either way, a photo that is not stored leaves an internal note in the
 * timeline with the reason (#69), so the syndic knows one was sent.
 */
class StoreOccurrenceMedia implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Accepted types, by the bytes (not by what the provider claims). */
    public const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public int $tries = 3;

    /** @var list<int> seconds before the 2nd and 3rd attempts */
    public array $backoff = [10, 60];

    /** Below the Redis queue's retry_after (90s), with the 30s download timeout. */
    public int $timeout = 60;

    /**
     * Why a photo was not stored: the code goes in the note's payload, the
     * text in its body (#69).
     */
    public const FAILURES = [
        'no_instance' => 'o condomínio está sem WhatsApp conectado',
        'too_large' => 'arquivo vazio ou maior que 5 MB',
        'not_accepted' => 'formato não aceito (só JPEG, PNG ou WebP)',
        'unreadable' => 'a imagem não pôde ser lida',
        'download_failed' => 'não foi possível baixar ou salvar o arquivo',
    ];

    /** InvalidArgumentException codes thrown by sanitize(), by failure. */
    private const SANITIZE_FAILURES = [1 => 'too_large', 2 => 'not_accepted', 3 => 'unreadable'];

    public function __construct(
        public readonly string $occurrenceId,
        public readonly string $messageId,
        public readonly ?string $caption = null,
    ) {}

    public function handle(WhatsAppProviderInterface $whatsapp, OccurrenceService $occurrences): void
    {
        $occurrence = Occurrence::find($this->occurrenceId);

        // Deleted meanwhile, or already stored by an earlier attempt.
        if (! $occurrence || OccurrenceMedia::withTrashed()->where('provider_message_id', $this->messageId)->exists()) {
            return;
        }

        $instance = WhatsappInstance::where('condominium_id', $occurrence->condominium_id)->value('instance_id');
        if (! $instance) {
            $this->drop($occurrences, $occurrence, 'no_instance', 'Condominium has no WhatsApp instance.');

            return;
        }

        $file = $whatsapp->downloadMedia($instance, $this->messageId);

        try {
            [$contents, $mimeType] = self::sanitize($file->contents);
        } catch (InvalidArgumentException $e) {
            $this->drop($occurrences, $occurrence, self::SANITIZE_FAILURES[$e->getCode()] ?? 'unreadable', $e->getMessage());

            return;
        }

        $disk = Storage::disk(OccurrenceMedia::DISK);
        $path = "condos/{$occurrence->condominium_id}/occurrences/{$occurrence->id}/"
            .Str::uuid().'.'.self::EXTENSIONS[$mimeType];

        if (! $disk->put($path, $contents)) {
            throw new RuntimeException("Could not write {$path}.");
        }

        try {
            $occurrences->attachMedia($occurrence, $path, $mimeType, strlen($contents), $this->messageId, $this->caption);
        } catch (Throwable $e) {
            $disk->delete($path);

            throw $e;
        }
    }

    /**
     * The image without metadata, and its MIME type read from the bytes.
     *
     * @return array{0: string, 1: string}
     *
     * @throws InvalidArgumentException when it is not an accepted image
     */
    public static function sanitize(string $contents): array
    {
        if ($contents === '' || strlen($contents) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Image empty or larger than '.self::MAX_BYTES.' bytes.', 1);
        }

        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (! isset(self::EXTENSIONS[$mimeType])) {
            throw new InvalidArgumentException("Type {$mimeType} is not accepted.", 2);
        }

        $clean = ImageMetadata::strip($contents, $mimeType);

        $size = @getimagesizefromstring($clean);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new InvalidArgumentException('Not a readable image.', 3);
        }

        return [$clean, $mimeType];
    }

    private function drop(OccurrenceService $occurrences, Occurrence $occurrence, string $failure, string $reason): void
    {
        Log::warning('Occurrence photo not stored', [
            'occurrence_id' => $occurrence->id,
            'message_id' => $this->messageId,
            'reason' => $reason,
        ]);

        $this->noteFailure($occurrences, $occurrence, $failure);
    }

    /**
     * The internal note of a photo not stored (#69). Only the code and the
     * provider's message id go in the payload; errors stay in the log.
     * Written once per photo, even if the job runs again.
     */
    private function noteFailure(OccurrenceService $occurrences, Occurrence $occurrence, string $failure): void
    {
        $noted = $occurrence->events()
            ->where('type', OccurrenceEventType::INTERNAL_NOTE)
            ->where('payload->provider_message_id', $this->messageId)
            ->whereNotNull('payload->media_failure')
            ->exists();

        if ($noted) {
            return;
        }

        $occurrences->addSystemNote(
            $occurrence,
            'Foto enviada pelo morador não pôde ser salva: '.self::FAILURES[$failure].'.',
            ['media_failure' => $failure, 'provider_message_id' => $this->messageId],
        );
    }

    public function failed(?Throwable $e): void
    {
        Log::error('Occurrence photo not stored after retries', [
            'occurrence_id' => $this->occurrenceId,
            'message_id' => $this->messageId,
            'error' => $e ? class_basename($e).': '.$e->getMessage() : null,
        ]);

        // A note in the timeline, unless the occurrence is gone or the photo
        // got stored after all. Never throws: the failure is logged above.
        try {
            $occurrence = Occurrence::find($this->occurrenceId);
            if ($occurrence && ! OccurrenceMedia::withTrashed()->where('provider_message_id', $this->messageId)->exists()) {
                $this->noteFailure(app(OccurrenceService::class), $occurrence, 'download_failed');
            }
        } catch (Throwable $noteError) {
            Log::error('Could not note the occurrence photo not stored', [
                'occurrence_id' => $this->occurrenceId,
                'error' => class_basename($noteError).': '.$noteError->getMessage(),
            ]);
        }
    }
}
