<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Synchronous only: plaintext codes must never be serialized to a queue. */
class AdminEmailMfaCodeMail extends Mailable
{
    public function __construct(#[\SensitiveParameter] public readonly string $proof) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Origin Wallet Admin sign-in verification');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-email-mfa-code');
    }
}
