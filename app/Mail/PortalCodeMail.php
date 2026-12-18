<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** One-time sign-in code for the owner portal. */
class PortalCodeMail extends Mailable
{
    public function __construct(public string $code, public string $clinicName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('portal.mail_subject', ['clinic' => $this->clinicName]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.portal-code');
    }
}
