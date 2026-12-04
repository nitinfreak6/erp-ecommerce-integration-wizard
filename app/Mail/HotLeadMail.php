<?php

namespace App\Mail;

use App\Models\Lead;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Instant alert to sales when a lead scores hot. */
class HotLeadMail extends Mailable
{
    /** @param list<string> $reasons */
    public function __construct(public Lead $lead, public array $reasons) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Hot lead: {$this->lead->name}".($this->lead->company ? " ({$this->lead->company})" : ''));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.hot-lead');
    }
}
