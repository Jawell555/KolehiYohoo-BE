<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CourseProgramsAddedMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, string>  $programNames
     */
    public function __construct(
        public string $recipientName,
        public string $universityName,
        public array $programNames,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'KolehiYohoo - New Programs Added to '.$this->universityName,
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.course-programs-added');
    }

    public function attachments(): array
    {
        return [];
    }
}
