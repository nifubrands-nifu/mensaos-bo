<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The one-time code a member types to sign in to the loyalty app. */
class MemberCodeMail extends Mailable
{
    public function __construct(public readonly string $code, public readonly int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your '.config('app.name').' sign-in code');
    }

    public function content(): Content
    {
        return new Content(text: 'emails.member_code', with: ['code' => $this->code, 'minutes' => $this->minutes]);
    }
}
