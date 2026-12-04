<?php

namespace App\Console\Commands;

use App\Models\SyncRun;
use App\Models\SyncSession;
use Illuminate\Console\Command;

/**
 * Stored connection details are only kept while a visitor is actively working.
 * Anything idle past the limit is wiped, unless a transfer is still running.
 */
class PurgeCredentials extends Command
{
    protected $signature = 'wizard:purge-credentials';

    protected $description = 'Remove stored connection details from idle or finished syncs';

    public function handle(): int
    {
        $hours = (int) config('wizard.credential_ttl_hours', 24);
        $purged = 0;

        SyncSession::query()
            ->where(fn ($q) => $q->whereNotNull('source_credentials')->orWhereNotNull('target_credentials'))
            ->where(fn ($q) => $q
                ->where('status', SyncSession::STATUS_COMPLETED)
                ->orWhere('last_activity_at', '<=', now()->subHours($hours))
                ->orWhere(fn ($old) => $old->whereNull('last_activity_at')->where('updated_at', '<=', now()->subHours($hours))))
            ->whereDoesntHave('runs', fn ($q) => $q->whereIn('status', [SyncRun::STATUS_QUEUED, SyncRun::STATUS_RUNNING]))
            ->each(function (SyncSession $session) use (&$purged) {
                $session->purgeCredentials();
                $purged++;
            });

        $this->info("Removed connection details from {$purged} sync(s).");

        return self::SUCCESS;
    }
}
