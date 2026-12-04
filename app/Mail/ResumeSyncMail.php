<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ResumeSyncMail extends Mailable
{
    /** @param string $kind saved | reminder_1h | reminder_24h */
    public function __construct(public string $name, public string $url, public string $kind = 'saved') {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: match ($this->kind) {
            'reminder_1h' => 'Your free sync is waiting',
            'reminder_24h' => 'Finish your free sync',
            default => 'Pick up your free sync where you left off',
        });
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.resume-sync');
    }
}
