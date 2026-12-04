<?php

namespace App\Console\Commands;

use App\Models\SyncSession;
use App\Services\WizardLinks;
use Illuminate\Console\Command;

/**
 * "Save and finish later" reminders: one email 1 hour and one 24 hours after
 * the visitor saved. Each is sent once. If the scheduler was down and both
 * are overdue, only the 24-hour one goes out.
 */
class SendWizardReminders extends Command
{
    protected $signature = 'wizard:send-reminders';

    protected $description = 'Email reminders to visitors who saved their free sync to finish later';

    public function handle(WizardLinks $links): int
    {
        $sent = 0;

        SyncSession::query()
            ->where('status', SyncSession::STATUS_IN_PROGRESS)
            ->whereNotNull('saved_at')
            ->whereNotNull('user_id')
            ->whereNull('reminder_24h_sent_at')
            ->where('saved_at', '<=', now()->subHour())
            ->with('user')
            ->each(function (SyncSession $session) use ($links, &$sent) {
                $due24 = $session->saved_at->lte(now()->subDay());

                if ($due24) {
                    $kind = 'reminder_24h';
                } elseif ($session->reminder_1h_sent_at === null) {
                    $kind = 'reminder_1h';
                } else {
                    return;
                }

                $links->sendResume($session, $kind);

                $session->forceFill($due24
                    ? ['reminder_24h_sent_at' => now(), 'reminder_1h_sent_at' => $session->reminder_1h_sent_at ?? now()]
                    : ['reminder_1h_sent_at' => now()]
                )->save();
                $sent++;
            });

        $this->info("Sent {$sent} reminder(s).");

        return self::SUCCESS;
    }
}
