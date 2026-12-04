<?php

namespace App\Mail;

use App\Models\SyncSession;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The visitor's results, with the full record list attached as a CSV. */
class ResultsReportMail extends Mailable
{
    /**
     * @param  array{created:int,skipped:int,failed:int,total:int,failed_runs:int}  $totals
     * @param  list<array{entity:string,message:string,fix:string,count:int,records:list<string>}>  $fixList
     */
    public function __construct(
        public SyncSession $session,
        public array $totals,
        public array $fixList,
        private string $csv,
        public string $resultsUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Your sync results: {$this->session->sourcePlatform->name} to {$this->session->targetPlatform->name}");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.results-report');
    }

    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->csv, 'sync-report.csv')->withMime('text/csv')];
    }
}
