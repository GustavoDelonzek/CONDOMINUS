<?php

namespace App\Mail;

use App\Models\Condominium;
use App\Support\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells a syndic who got WhatsAppDisconnected that the connection is back
 * (#47). Sent only for a drop that was alerted.
 */
class WhatsAppReconnected extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public Condominium $condominium,
        public CarbonImmutable $disconnectedAt,
    ) {
        $this->onQueue('notifications');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: "WhatsApp do {$this->condominium->name} conectado de novo");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.whatsapp-reconnected', with: [
            'since' => LocalDate::format($this->disconnectedAt, $this->condominium->timezone ?? config('app.timezone')),
        ]);
    }
}
