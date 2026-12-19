<?php

namespace App\Jobs;

use App\Contracts\WhatsAppProviderInterface;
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
            $this->drop($occurrence, 'Condominium has no WhatsApp instance.');

            return;
        }

        $file = $whatsapp->downloadMedia($instance, $this->messageId);

        try {
            [$contents, $mimeType] = self::sanitize($file->contents);
        } catch (InvalidArgumentException $e) {
            $this->drop($occurrence, $e->getMessage());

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
            throw new InvalidArgumentException('Image empty or larger than '.self::MAX_BYTES.' bytes.');
        }

        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (! isset(self::EXTENSIONS[$mimeType])) {
            throw new InvalidArgumentException("Type {$mimeType} is not accepted.");
        }

        $clean = ImageMetadata::strip($contents, $mimeType);

        $size = @getimagesizefromstring($clean);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new InvalidArgumentException('Not a readable image.');
        }

        return [$clean, $mimeType];
    }

    private function drop(Occurrence $occurrence, string $reason): void
    {
        Log::warning('Occurrence photo not stored', [
            'occurrence_id' => $occurrence->id,
            'message_id' => $this->messageId,
            'reason' => $reason,
        ]);
    }

    public function failed(?Throwable $e): void
    {
        Log::error('Occurrence photo not stored after retries', [
            'occurrence_id' => $this->occurrenceId,
            'message_id' => $this->messageId,
            'error' => $e ? class_basename($e).': '.$e->getMessage() : null,
        ]);
    }
}
