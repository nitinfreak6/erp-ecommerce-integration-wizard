<?php

namespace App\Services;

use App\Models\SyncRun;
use App\Models\SyncRunRecord;
use App\Models\SyncSession;

/**
 * What a visitor may still move for free. The same numbers drive the step 6
 * check and the engine, so a forged form cannot get past them.
 *
 *  per_run   records in one run: the admin setting, or the visitor's campaign override
 *  per_flow  records created or updated across all runs of one sync
 *  topup     extra records an admin granted this lead; it raises both limits
 *  cap       what this run may move right now
 */
class FreeLimits
{
    public function __construct(private readonly WizardSettings $settings) {}

    /** @return array{per_run:int,per_flow:int,topup:int,used:int,cap:int} */
    public function for(SyncSession $session): array
    {
        $limits = $this->settings->group('free_limits');
        $perRun = (int) $limits['records_per_run'];
        $perFlow = (int) $limits['records_per_flow'];

        if (filled($code = $session->lead?->campaign)) {
            foreach ($limits['campaigns'] ?? [] as $campaign) {
                if (strcasecmp((string) ($campaign['code'] ?? ''), $code) === 0 && ! empty($campaign['records_per_run'])) {
                    $perRun = (int) $campaign['records_per_run'];
                    $perFlow = max($perFlow, $perRun);
                    break;
                }
            }
        }

        $topup = (int) ($session->lead?->topup_records ?? 0);
        $moved = SyncRun::where('sync_session_id', $session->id)
            ->where('mode', SyncRun::MODE_LIVE)
            ->where('status', '!=', SyncRun::STATUS_FAILED);
        // A record that was updated was moved too, so it counts towards the free total.
        $used = (int) (clone $moved)->sum('created')
            + SyncRunRecord::whereIn('sync_run_id', (clone $moved)->select('id'))->where('status', SyncRunRecord::STATUS_UPDATED)->count();

        return [
            'per_run' => $perRun + $topup,
            'per_flow' => $perFlow + $topup,
            'topup' => $topup,
            'used' => $used,
            'cap' => max(0, min($perRun + $topup, $perFlow + $topup - $used)),
        ];
    }
}
