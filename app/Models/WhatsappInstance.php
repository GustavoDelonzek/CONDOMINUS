<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCondominium;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class WhatsappInstance extends Model
{
    use BelongsToCondominium, HasUuids;

    protected $table = 'whatsapp_instances';

    protected $fillable = [
        'condominium_id',
        'instance_id',
        'instance_token',
        'status',
        'phone_number_connected',
        'webhook_secret_hash',
        'status_checked_at',
        'disconnected_at',
        'disconnect_alerted_at',
    ];

    /** The provider's state of a working connection (Evolution: "open"). */
    public const CONNECTED = 'open';

    protected $hidden = [
        'instance_token',
        'webhook_secret_hash',
    ];

    protected function casts(): array
    {
        return [
            'status_checked_at' => 'immutable_datetime',
            'disconnected_at' => 'immutable_datetime',
            'disconnect_alerted_at' => 'immutable_datetime',
        ];
    }

    public function isConnected(): bool
    {
        return $this->status === self::CONNECTED;
    }

    /**
     * Create a new webhook secret, keep only its hash and return the secret
     * to hand to the provider (#8).
     */
    public function rotateWebhookSecret(): string
    {
        $secret = self::newWebhookSecret();
        $this->storeWebhookSecret($secret);

        return $secret;
    }

    public static function newWebhookSecret(): string
    {
        return Str::random(48);
    }

    public function storeWebhookSecret(string $secret): void
    {
        $this->forceFill(['webhook_secret_hash' => hash('sha256', $secret)])->save();
    }

    /**
     * Constant-time check of the secret received with a webhook call.
     */
    public function hasWebhookSecret(?string $secret): bool
    {
        return $this->webhook_secret_hash !== null
            && is_string($secret)
            && hash_equals($this->webhook_secret_hash, hash('sha256', $secret));
    }

    public function condominium(): BelongsTo
    {
        return $this->belongsTo(Condominium::class);
    }
}
