<?php

namespace App\Services;

use App\Mail\HotLeadMail;
use App\Models\Lead;
use Illuminate\Support\Facades\Mail;

/**
 * Scores a lead from the weights an admin sets, labels it hot / warm / cold,
 * and routes it. Only the hot alert is sent automatically; warm follow-up and
 * cold nurture are recorded as the temperature for the team to act on.
 */
class LeadScorer
{
    private const FREE_MAIL = [
        'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.uk', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com',
        'icloud.com', 'me.com', 'aol.com', 'proton.me', 'protonmail.com', 'gmx.com', 'mail.com', 'zoho.com',
    ];

    private const DECISION_MAKER = '/\b(owner|founder|co-?founder|ceo|coo|cfo|cto|cio|president|vp|vice president|director|head|chief|partner|manager|gm|general manager)\b/i';

    public function __construct(private readonly WizardSettings $settings) {}

    /** @return array{score:int,temperature:string,reasons:list<string>} */
    public function evaluate(Lead $lead): array
    {
        $w = $this->settings->get('lead_rules.weights', []);
        $score = 0;
        $reasons = [];
        $add = function (string $key, string $why) use (&$score, &$reasons, $w) {
            $points = (int) ($w[$key] ?? 0);
            if ($points !== 0) {
                $score += $points;
                $reasons[] = "{$why} (+{$points})";
            }
        };

        $domain = strtolower(substr((string) strrchr((string) $lead->email, '@'), 1));
        if ($domain !== '' && ! in_array($domain, self::FREE_MAIL, true)) {
            $add('work_email', 'Work email');
        }

        $skus = (int) $lead->sku_count;
        if ($skus >= 5000) {
            $add('sku_count_5000', '5,000+ SKUs');
        } elseif ($skus >= 500) {
            $add('sku_count_500', '500+ SKUs');
        }

        $orders = (int) $lead->monthly_orders;
        if ($orders >= 5000) {
            $add('orders_5000', '5,000+ orders a month');
        } elseif ($orders >= 500) {
            $add('orders_500', '500+ orders a month');
        }

        if (count((array) $lead->channels) >= 2) {
            $add('multi_channel', 'Sells on 2+ channels');
        }

        if ($lead->timeline === 'now') {
            $add('timeline_now', 'Wants it running right away');
        } elseif ($lead->timeline === 'quarter') {
            $add('timeline_quarter', 'Wants it this quarter');
        }

        if (preg_match(self::DECISION_MAKER, (string) $lead->job_title)) {
            $add('decision_maker_role', 'Decision-maker role');
        }

        if ($lead->needs_support) {
            $add('needs_support', 'Asked for engineer help');
        }

        $score = max(0, min(100, $score));
        $hot = (int) $this->settings->get('lead_rules.hot_threshold', 70);
        $warm = (int) $this->settings->get('lead_rules.warm_threshold', 40);

        return [
            'score' => $score,
            'temperature' => $score >= $hot ? 'hot' : ($score >= $warm ? 'warm' : 'cold'),
            'reasons' => $reasons,
        ];
    }

    /** Score, save, and send the one-time hot alert. */
    public function scoreAndRoute(Lead $lead): Lead
    {
        $result = $this->evaluate($lead);
        // scored_at marks when the lead got its current label; the follow-up emails are timed from it.
        $changed = $lead->scored_at === null || $lead->temperature !== $result['temperature'];
        $lead->forceFill(array_filter([
            'score' => $result['score'],
            'temperature' => $result['temperature'],
            'scored_at' => $changed ? now() : null,
        ], fn ($v) => $v !== null))->save();

        $to = $this->settings->get('lead_rules.routing.hot_alert_email');
        if ($result['temperature'] === 'hot' && $lead->hot_alert_sent_at === null && filled($to)) {
            Mail::to($to)->send(new HotLeadMail($lead, $result['reasons']));
            $lead->forceFill(['hot_alert_sent_at' => now()])->save();
        }

        return $lead;
    }
}
