<?php

namespace App\Services;

use App\Http\Controllers\WizardController;
use App\Models\SyncRun;
use App\Models\SyncRunRecord;
use App\Models\SyncSession;
use Illuminate\Support\Collection;

/** What happened in a sync's real runs: totals, the fix list, and the CSV the visitor can keep. */
class ResultsReport
{
    private const STATUS_LABELS = [
        SyncRunRecord::STATUS_CREATED => 'Created',
        SyncRunRecord::STATUS_UPDATED => 'Updated',
        SyncRunRecord::STATUS_SKIPPED_DUPLICATE => 'Already existed',
        SyncRunRecord::STATUS_FAILED => 'Needs attention',
        SyncRunRecord::STATUS_DEFERRED => 'Left for a bigger run',
    ];

    public function __construct(private readonly FixList $fixes) {}

    /** The session's real (not dry) runs, with every record. */
    public function runs(SyncSession $session): Collection
    {
        return $session->runs()->where('mode', SyncRun::MODE_LIVE)->with('records')->orderBy('id')->get();
    }

    /** @return array{created:int,updated:int,skipped:int,failed:int,total:int,failed_runs:int} the runs come with their records */
    public function totals(Collection $runs): array
    {
        return [
            'created' => (int) $runs->sum('created'),
            'updated' => (int) $runs->sum(fn ($run) => $run->records->where('status', SyncRunRecord::STATUS_UPDATED)->count()),
            'skipped' => (int) $runs->sum('skipped'),
            'failed' => (int) $runs->sum('failed'),
            'total' => (int) $runs->sum('total'),
            'failed_runs' => $runs->where('status', SyncRun::STATUS_FAILED)->count(),
        ];
    }

    /**
     * Everything that needs attention, grouped so that 40 products with the same problem are one entry
     * with one instruction and a list of names. A run that failed as a whole is an entry too, so nothing
     * is hidden.
     *
     * @return list<array{entity:string,message:string,fix:string,count:int,records:list<string>}>
     */
    public function fixList(SyncSession $session, Collection $runs): array
    {
        $source = $session->sourcePlatform->name;
        $target = $session->targetPlatform->name;
        $groups = [];
        $add = function (string $label, string $message, string $record) use (&$groups, $source, $target) {
            $key = $label.'|'.$message;
            $groups[$key] ??= ['entity' => $label, 'message' => $message, 'fix' => $this->fixes->suggest($message, $source, $target), 'count' => 0, 'records' => []];
            $groups[$key]['count']++;
            $groups[$key]['records'][] = $record;
        };

        foreach ($runs as $run) {
            $label = WizardController::ENTITIES[$run->entity] ?? $run->entity;

            if ($run->status === SyncRun::STATUS_FAILED) {
                $add($label, (string) $run->error, "All {$label}");

                continue;
            }
            foreach ($run->records->where('status', SyncRunRecord::STATUS_FAILED) as $rec) {
                $add($label, (string) $rec->message, $this->recordName($rec));
            }
        }

        return array_values($groups);
    }

    public function csv(SyncSession $session): string
    {
        $session->loadMissing(['sourcePlatform', 'targetPlatform']);
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Data', 'Record', 'Key', 'Status', 'Details', 'How to fix', "ID in {$session->sourcePlatform->name}", "ID in {$session->targetPlatform->name}"]);

        foreach ($this->runs($session) as $run) {
            $label = WizardController::ENTITIES[$run->entity] ?? $run->entity;

            if ($run->status === SyncRun::STATUS_FAILED) {
                fputcsv($out, $this->safe([$label, "All {$label}", '', 'Run failed', (string) $run->error,
                    $this->fixes->suggest((string) $run->error, $session->sourcePlatform->name, $session->targetPlatform->name), '', '']));

                continue;
            }
            foreach ($run->records as $rec) {
                $failed = $rec->status === SyncRunRecord::STATUS_FAILED;
                $cells = $this->safe([
                    $label, $this->recordName($rec), (string) $rec->match_key,
                    ($rec->payload['warn'] ?? false) ? ($run->entity === 'products' ? 'Not updated' : 'Not copied') : (self::STATUS_LABELS[$rec->status] ?? $rec->status), (string) $rec->message,
                    $failed ? $this->fixes->suggest((string) $rec->message, $session->sourcePlatform->name, $session->targetPlatform->name) : '',
                    $rec->sourceId(),
                    (string) $rec->target_ref,
                ]);
                // The key (a SKU) and both ids are codes, not quantities: keep them as typed.
                foreach ([2, 6, 7] as $i) {
                    $cells[$i] = $this->asText($cells[$i]);
                }
                fputcsv($out, $cells);
            }
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    private function recordName(SyncRunRecord $rec): string
    {
        return (string) ($rec->payload['name'] ?? $rec->match_key ?? 'Record '.$rec->source_ref);
    }

    /**
     * Names and messages come from the visitor's other systems. A cell that starts with = + - @ would be run
     * as a formula when the file is opened in a spreadsheet, so those are neutralised.
     *
     * @param  list<string>  $cells
     * @return list<string>
     */
    /**
     * A spreadsheet turns "15869683925103" into 1.58699E+13 and drops the real digits, and "00123" into 123.
     * A code made only of digits that would suffer that is written as ="15869683925103", which Excel, Google Sheets
     * and LibreOffice all show exactly as it is. Only digits can ever get this treatment, so it cannot carry a formula.
     */
    private function asText(string $code): string
    {
        return preg_match('/^(?:\d{11,}|0\d+)$/', $code) === 1 ? '="'.$code.'"' : $code;
    }

    private function safe(array $cells): array
    {
        return array_map(
            fn (string $c) => $c !== '' && str_contains("=+-@\t\r", $c[0]) ? "'".$c : $c,
            $cells,
        );
    }
}
