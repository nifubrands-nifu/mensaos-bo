<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A reservation message in the body of an email. The text is already written and has no markup. */
class ReservationMail extends Mailable
{
    public function __construct(public readonly string $mailSubject, public readonly string $bodyText, public readonly string $siteName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->mailSubject);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.reservation', with: ['body' => $this->bodyText, 'site' => $this->siteName]);
    }
}
