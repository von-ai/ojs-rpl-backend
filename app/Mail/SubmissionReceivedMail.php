<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SubmissionReceivedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $name,
        public string $submissionNumber,
        public string $title,
        public string $submittedAt
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[SIRIDA] Naskah Anda Telah Kami Terima ('.$this->submissionNumber.')');
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.author.submission-received',
            with: [
                'name' => $this->name,
                'submissionNumber' => $this->submissionNumber,
                'title' => $this->title,
                'submittedAt' => $this->submittedAt,
            ]
        );
    }
}
