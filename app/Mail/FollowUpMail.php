<?php

namespace App\Mail;

use App\Models\Lead;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/** One follow-up to a visitor who tried the free sync: warm leads get an offer, cold leads a gentle nudge. */
class FollowUpMail extends Mailable
{
    /**
     * @param  string  $kind  warm | cold
     * @param  string|null  $actionUrl  the booking page for warm leads, the wizard for cold ones
     */
    public function __construct(
        public Lead $lead,
        public string $kind,
        public string $unsubscribeUrl,
        public ?string $actionUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->kind === 'warm'
            ? 'Moving all of your data, not just a sample'
            : 'Still thinking about syncing your systems?');
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.follow-up');
    }

    /** Lets mail apps offer a one-click unsubscribe. */
    public function headers(): Headers
    {
        return new Headers(text: [
            'List-Unsubscribe' => '<'.$this->unsubscribeUrl.'>',
        ]);
    }
}
