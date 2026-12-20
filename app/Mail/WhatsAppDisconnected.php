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
 * Tells a syndic that the condominium's WhatsApp is disconnected (#47):
 * the bot answers no one until the QR code is read again in the panel.
 */
class WhatsAppDisconnected extends Mailable implements ShouldQueue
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
        return new Envelope(subject: "WhatsApp do {$this->condominium->name} desconectado");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.whatsapp-disconnected', with: [
            'since' => LocalDate::format($this->disconnectedAt, $this->condominium->timezone ?? config('app.timezone')),
        ]);
    }
}
