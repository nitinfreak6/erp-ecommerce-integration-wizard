<?php

return [
    // Hours of inactivity after which a visitor's stored connection details are removed.
    'credential_ttl_hours' => (int) env('WIZARD_CREDENTIAL_TTL_HOURS', 24),

    // How long after a lead is scored the one follow-up email goes out (when an admin has switched it on).
    'warm_followup_after_hours' => (int) env('WIZARD_WARM_FOLLOWUP_HOURS', 24),
    'cold_nurture_after_hours' => (int) env('WIZARD_COLD_NURTURE_HOURS', 72),

    // Printed under follow-up emails. Marketing email laws expect a postal address; set it before switching those on.
    'company_address' => env('WIZARD_COMPANY_ADDRESS'),
];
