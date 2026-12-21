<?php

namespace App\Models;

use App\Enums\ReservationStatus;
use App\Http\Services\DashboardService;
use App\Models\Concerns\BelongsToCondominium;
use App\Models\Concerns\HasProtocolNumber;
use App\Services\Notifications\PanelNotifier;
use App\Support\ProtocolNumber;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Reservation extends Model
{
    use BelongsToCondominium, HasFactory, HasProtocolNumber, HasUuids, SoftDeletes;

    protected $table = 'reservations';

    protected $fillable = [
        'condominium_id',
        'user_id',
        'unit_id',
        'common_area_id',
        'start_time',
        'end_time',
        'status',
        'notes',
        'decided_at',
        'decided_by',
        'decision_reason',
        'canceled_at',
        'canceled_by',
        'cancel_reason',
    ];

    public static function protocolKind(): string
    {
        return ProtocolNumber::RESERVATION;
    }

    protected function casts(): array
    {
        return [
            'start_time' => 'datetime',
            'end_time' => 'datetime',
            'decided_at' => 'datetime',
            'canceled_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
        ];
    }

    /**
     * A change of status drops the cached summary of the panel, so the
     * pending list of the home and the menu counter follow the syndic's
     * decision at once (FRONTEND#61, FRONTEND#58). The bell of the panel
     * (FRONTEND#58): a request waiting for approval, a completed or
     * canceled reservation.
     */
    protected static function booted(): void
    {
        static::created(function (self $reservation) {
            app(PanelNotifier::class)->reservationRequested($reservation);
        });

        static::updated(function (self $reservation) {
            if (! $reservation->wasChanged('status')) {
                return;
            }

            DashboardService::forget($reservation->condominium_id);

            $previous = ReservationStatus::tryFrom((string) $reservation->getOriginal('status'));
            if ($previous !== null) {
                app(PanelNotifier::class)->reservationStatusChanged($reservation, $previous);
            }
        });
    }

    public function statusEnum(): ReservationStatus
    {
        return ReservationStatus::from($this->status);
    }

    public function condominium(): BelongsTo
    {
        return $this->belongsTo(Condominium::class, 'condominium_id', 'id');
    }

    public function commonArea(): BelongsTo
    {
        return $this->belongsTo(CommonArea::class, 'common_area_id', 'id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id', 'id');
    }

    /**
     * Notices to the resident about this reservation (#16): there is no
     * timeline of reservations, so the message_logs rows are the record.
     */
    public function notifications(): HasMany
    {
        return $this->hasMany(MessageLog::class, 'reservation_id', 'id');
    }

    /**
     * The last notice to the resident, for the panel (#16). Ordered rather
     * than latestOfMany(): that one takes MAX(id), and Postgres has no MAX
     * for uuid. Eager loading keeps the first row per reservation.
     */
    public function latestNotification(): HasOne
    {
        return $this->hasOne(MessageLog::class, 'reservation_id', 'id')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }
}
