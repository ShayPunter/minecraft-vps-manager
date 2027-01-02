<?php

use App\Servers\OutsideCheck;
use App\Servers\SchedulerAlerts;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The watchdog (#5283): move starting servers on, give up on ones that never come online,
// and stop idle ones (world saved first). Runs whether anyone has a page open or not.
// A pass that died holds the next ones up for 10 minutes at most, not Laravel's 24 hours (#7215).
Schedule::command('servers:watch')->everyMinute()->withoutOverlapping(10)
    ->onFailure(fn (SchedulerAlerts $alerts) => $alerts->failed('servers:watch'))
    // Someone outside warns when this stops (#9347).
    ->after(fn (OutsideCheck $check) => $check->afterWatch());

// Delete VPSes no run knows about, retry failed stops, alert on very long runs.
Schedule::command('servers:sweep')->everyTenMinutes()->withoutOverlapping(30)
    ->onFailure(fn (SchedulerAlerts $alerts) => $alerts->failed('servers:sweep'));

// Server logs (#5367) hold player names and IPs: keep them 14 days.
Schedule::command('servers:prune-logs')->daily()->withoutOverlapping();

// Password reset links that ran out (#7199): their rows hold email addresses.
Schedule::command('auth:clear-resets')->daily();

// Worlds of deleted servers (#6559) go for good after world_storage.keep_deleted_days.
Schedule::command('worlds:purge-deleted')->hourly()->withoutOverlapping();
