<?php

namespace App\Notifications;

use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;

/**
 * Laravel's database channel, also writing the condominium the
 * notification is about (notifications.condominium_id, FRONTEND#58): the
 * bell of the panel lists only the active condominium's.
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
            'condominium_id' => $notification instanceof PanelNotification ? $notification->condominiumId : null,
        ];
    }
}
