<?php

namespace App\Jobs;

use App\Models\SyncRun;
use App\Models\SyncSession;
use App\Services\SyncEngine;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Runs the real transfer in the background so the visitor's page never waits on a slow platform. */
class RunSyncJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $sessionId) {}

    public function handle(SyncEngine $engine): void
    {
        if ($session = SyncSession::find($this->sessionId)) {
            $engine->runQueued($session);
        }
    }

    /** If the worker dies mid-run, do not leave the page spinning forever. */
    public function failed(\Throwable $e): void
    {
        report($e);

        SyncRun::where('sync_session_id', $this->sessionId)
            ->whereIn('status', [SyncRun::STATUS_QUEUED, SyncRun::STATUS_RUNNING])
            ->update(['status' => SyncRun::STATUS_FAILED, 'finished_at' => now(), 'error' => 'The transfer stopped unexpectedly. Some records may already have been created.']);
    }
}
