<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Emails the vaccination certificate to the owner (SPEC 6.4). */
class VaccinationCertificateMail extends Mailable
{
    use Queueable;

    public function __construct(
        public string $petName,
        public string $clinicName,
        private readonly string $pdf,
        private readonly string $filename,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('care.cert.mail_subject', ['pet' => $this->petName]));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.certificate');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdf, $this->filename)->withMime('application/pdf')];
    }
}
