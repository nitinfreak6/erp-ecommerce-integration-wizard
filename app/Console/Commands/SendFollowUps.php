<?php

namespace App\Console\Commands;

use App\Mail\FollowUpMail;
use App\Models\Lead;
use App\Services\WizardSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * One follow-up email per lead, a while after they were scored: an offer for warm leads, a nudge for cold ones.
 * Each type is off until an admin switches it on, and nobody is emailed who has unsubscribed, who is already
 * talking to us (quote, call, support, "contact us for more") or who has converted.
 */
class SendFollowUps extends Command
{
    protected $signature = 'wizard:send-followups';

    protected $description = 'Send the warm follow-up and cold nurture emails that are due';

    /** Statuses that mean a person is already in touch with us, so an automatic email would be noise. */
    private const IN_CONVERSATION = [
        Lead::STATUS_CONVERTED, Lead::STATUS_SUPPORT, Lead::STATUS_QUOTE, Lead::STATUS_CALL, Lead::STATUS_OVER_LIMIT,
    ];

    public function handle(WizardSettings $settings): int
    {
        $routing = (array) $settings->get('lead_rules.routing', []);
        $sent = 0;

        $kinds = [
            'warm' => ['enabled' => (bool) ($routing['warm_followup_enabled'] ?? false), 'hours' => (int) config('wizard.warm_followup_after_hours', 24)],
            'cold' => ['enabled' => (bool) ($routing['cold_nurture_enabled'] ?? false), 'hours' => (int) config('wizard.cold_nurture_after_hours', 72)],
        ];

        foreach ($kinds as $kind => $rule) {
            if (! $rule['enabled']) {
                continue;
            }

            Lead::query()
                ->where('temperature', $kind)
                ->whereNotNull('email')
                ->whereNull('followup_sent_at')
                ->whereNull('unsubscribed_at')
                ->whereNotNull('scored_at')
                ->where('scored_at', '<=', now()->subHours($rule['hours']))
                ->whereNotIn('status', self::IN_CONVERSATION)
                ->each(function (Lead $lead) use ($kind, $routing, &$sent) {
                    try {
                        Mail::to($lead->email)->send(new FollowUpMail(
                            $lead, $kind,
                            URL::signedRoute('wizard.unsubscribe', ['lead' => $lead->id]),
                            $kind === 'warm' ? $this->bookingUrl($routing) : route('wizard.landing'),
                        ));
                    } catch (\Throwable $e) {
                        report($e);   // leave it unmarked so the next run tries again

                        return;
                    }

                    $lead->forceFill(['followup_sent_at' => now()])->save();
                    $sent++;
                });
        }

        $this->info("Sent {$sent} follow-up email(s).");

        return self::SUCCESS;
    }

    private function bookingUrl(array $routing): ?string
    {
        $url = (string) ($routing['booking_url'] ?? '');

        return preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }
}
