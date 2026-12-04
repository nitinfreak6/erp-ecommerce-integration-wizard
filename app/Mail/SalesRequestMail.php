<?php

namespace App\Mail;

use App\Models\Lead;
use App\Models\SyncSession;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A visitor asked for a quote or a call from the results page. */
class SalesRequestMail extends Mailable
{
    /** @param string $type quote | call */
    public function __construct(public Lead $lead, public SyncSession $session, public string $type) {}

    public function envelope(): Envelope
    {
        $what = $this->type === 'call' ? 'Call requested' : 'Quote requested';

        return new Envelope(subject: "{$what}: {$this->lead->name}".($this->lead->company ? " ({$this->lead->company})" : ''));
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.sales-request');
    }
}
