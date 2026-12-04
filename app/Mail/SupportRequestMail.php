<?php

namespace App\Mail;

use App\Models\SyncSession;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** "Let an engineer help me": tells the support inbox which visitor is stuck and where. */
class SupportRequestMail extends Mailable
{
    public function __construct(public SyncSession $session) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Engineer help requested: '.$this->session->user->email);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.support-request');
    }
}
