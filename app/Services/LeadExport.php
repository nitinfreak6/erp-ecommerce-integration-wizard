<?php

namespace App\Services;

use App\Http\Controllers\WizardController;
use App\Models\Lead;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The admin's list of leads as a spreadsheet. */
class LeadExport
{
    private const HEADINGS = [
        'Name', 'Email', 'Company', 'Role', 'Products (about)', 'Orders a month (about)', 'Sells on', 'Wants it running',
        'Score', 'Temperature', 'Status', 'Asked for help', 'Campaign', 'Waitlist for', 'Latest sync', 'Records created',
        'Unsubscribed', 'First seen',
    ];

    /** @param Collection<int,Lead> $leads */
    public function csv(Collection $leads): string
    {
        $leads->loadMissing(['syncSessions.sourcePlatform', 'syncSessions.targetPlatform', 'syncSessions.runs']);

        $out = fopen('php://temp', 'r+');
        // A byte-order mark, so Excel reads accents and non-Latin names correctly.
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::HEADINGS);

        foreach ($leads as $lead) {
            fputcsv($out, array_map($this->safe(...), $this->row($lead)));
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** @param Collection<int,Lead> $leads */
    public function download(Collection $leads): StreamedResponse
    {
        $csv = $this->csv($leads);

        return response()->streamDownload(
            function () use ($csv) {
                echo $csv;
            },
            'leads-'.now()->format('Y-m-d-His').'.csv',
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    /** @return list<string> */
    private function row(Lead $lead): array
    {
        $latest = $lead->syncSessions->sortByDesc('id')->first();
        $created = $lead->syncSessions->flatMap->runs->where('mode', 'live')->sum('created');

        return array_map(fn ($v) => (string) $v, [
            $lead->name,
            $lead->email,
            $lead->company,
            $lead->job_title,
            $lead->sku_count,
            $lead->monthly_orders,
            implode(', ', array_map(fn ($c) => WizardController::CHANNELS[$c] ?? $c, (array) $lead->channels)),
            $lead->timeline === null ? '' : (WizardController::TIMELINES[$lead->timeline] ?? $lead->timeline),
            $lead->score,
            $lead->temperature,
            $lead->status === null ? '' : ucfirst(str_replace('_', ' ', $lead->status)),
            $lead->needs_support ? 'Yes' : 'No',
            $lead->campaign,
            $lead->waitlist_platform,
            $latest?->sourcePlatform && $latest?->targetPlatform ? "{$latest->sourcePlatform->name} to {$latest->targetPlatform->name}" : '',
            (int) $created,
            $lead->unsubscribed_at?->format('Y-m-d H:i'),
            $lead->created_at?->format('Y-m-d H:i'),
        ]);
    }

    /**
     * Visitors type these values. A cell that starts with = + - @ (or a tab or line break) would be run as a
     * formula when the file is opened in a spreadsheet, so it is neutralised.
     */
    private function safe(string $cell): string
    {
        return $cell !== '' && str_contains("=+-@\t\r\n", $cell[0]) ? "'".$cell : $cell;
    }
}
