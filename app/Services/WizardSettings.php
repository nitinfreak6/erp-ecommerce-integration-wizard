<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;

/**
 * Admin-editable settings with built-in defaults.
 *
 * Groups: free_limits, lead_rules. Stored as one JSON row per group in
 * app_settings; missing keys fall back to DEFAULTS so a fresh install works.
 */
class WizardSettings
{
    public const DEFAULTS = [
        'free_limits' => [
            'records_per_run' => 50,    // max records moved in a single run
            'records_per_flow' => 100,  // max records per source→target flow (all runs)
            'max_topups_per_lead' => 2, // how many top-ups an admin can grant one lead
            'topup_size' => 50,         // records added by one top-up
            'campaigns' => [],          // e.g. [['code' => 'expo26', 'records_per_run' => 200]]
        ],
        'lead_rules' => [
            'weights' => [
                'work_email' => 10,         // non-free-mail domain
                'sku_count_500' => 15,      // 500+ SKUs
                'sku_count_5000' => 25,     // 5000+ SKUs (replaces the 500 tier)
                'orders_500' => 15,         // 500+ orders / month
                'orders_5000' => 25,        // 5000+ orders / month (replaces the 500 tier)
                'multi_channel' => 10,      // 2+ channels
                'timeline_now' => 25,       // "immediately" / "this month"
                'timeline_quarter' => 15,   // "this quarter"
                'decision_maker_role' => 10,
                'needs_support' => 5,       // asked for engineer help
            ],
            'hot_threshold' => 70,
            'warm_threshold' => 40,
            'routing' => [
                'hot_alert_email' => null,      // instant sales alert goes here
                // Off until an admin switches them on: they email people who have not asked for a newsletter.
                'warm_followup_enabled' => false,
                'cold_nurture_enabled' => false,
                'support_email' => null,        // "Let an engineer help me" requests
                'sales_email' => null,          // quote and call requests from the results page
                'booking_url' => null,          // "Book a call" sends visitors here (e.g. a Calendly link)
            ],
        ],
    ];

    public function group(string $group): array
    {
        $stored = Cache::remember("wizard_settings.$group", 300, function () use ($group) {
            return AppSetting::find($group)?->value ?? [];
        });

        // Stored values override defaults key by key (lists such as campaigns replace wholesale).
        return array_replace_recursive(self::DEFAULTS[$group] ?? [], $stored);
    }

    public function get(string $path, mixed $default = null): mixed
    {
        [$group, $rest] = array_pad(explode('.', $path, 2), 2, null);
        $data = $this->group($group);

        return $rest === null ? $data : Arr::get($data, $rest, $default);
    }

    public function save(string $group, array $value): void
    {
        AppSetting::updateOrCreate(['key' => $group], ['value' => $value]);
        Cache::forget("wizard_settings.$group");
    }
}
