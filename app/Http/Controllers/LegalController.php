<?php

namespace App\Http\Controllers;

use App\Services\WizardSettings;

/** The privacy notice and the terms of use. Plain pages, open to everyone. */
class LegalController extends Controller
{
    public function __construct(private readonly WizardSettings $settings) {}

    public function privacy()
    {
        return view('legal.privacy', $this->shared());
    }

    public function terms()
    {
        return view('legal.terms', $this->shared());
    }

    private function shared(): array
    {
        return [
            // Where people can write to us. Falls back to the website until an admin sets a sales email.
            'contactEmail' => $this->settings->get('lead_rules.routing.sales_email') ?: null,
            'credentialHours' => (int) config('wizard.credential_ttl_hours', 24),
            'perRun' => (int) $this->settings->get('free_limits.records_per_run', 50),
            'perFlow' => (int) $this->settings->get('free_limits.records_per_flow', 100),
            'updated' => 'November 2026',
        ];
    }
}
