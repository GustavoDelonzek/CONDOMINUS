<?php

namespace App\Notifications;

use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Laravel's database channel, also writing the condominium the
 * notification is about (notifications.condominium_id, FRONTEND#58): the
 * bell of the panel lists only the active condominium's.
 *
 * The id is a UUID v7 (time-ordered, monotonic within the millisecond)
 * instead of Laravel's random v4: created_at has second precision, so
 * notifications born in the same second are ordered by id, and a random
 * id would put them in arbitrary order in the bell.
 */
class PanelDatabaseChannel extends DatabaseChannel
{
    /**
     * @param  mixed  $notifiable
     * @return array<string, mixed>
     */
    protected function buildPayload($notifiable, Notification $notification)
    {
        return [
            ...parent::buildPayload($notifiable, $notification),
            'id' => (string) Str::uuid7(),
            'condominium_id' => $notification instanceof PanelNotification ? $notification->condominiumId : null,
        ];
    }
}
