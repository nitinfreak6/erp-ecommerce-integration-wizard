<?php

use Illuminate\Support\Facades\Schedule;

// Needs `php artisan schedule:work` (dev) or a cron entry running `schedule:run` every minute (production).
Schedule::command('wizard:send-reminders')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('wizard:purge-credentials')->hourly()->withoutOverlapping();
Schedule::command('wizard:send-followups')->hourly()->withoutOverlapping();
