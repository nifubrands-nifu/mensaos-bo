<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A plain staff notice (a certificate about to expire, a leave decision). The text is already written and has no markup. */
class StaffNoticeMail extends Mailable
{
    public function __construct(public readonly string $mailSubject, public readonly string $bodyText) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->mailSubject);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.reservation', with: ['body' => $this->bodyText, 'site' => 'MensaOS Back Office']);
    }
}
