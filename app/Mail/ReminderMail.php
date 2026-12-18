<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Email copy or fallback of a reminder text (SPEC 6.4). */
class ReminderMail extends Mailable
{
    use Queueable;

    public function __construct(public string $text, public string $clinicName) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('reminders.mail_subject', ['clinic' => $this->clinicName]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.reminder');
    }
}
