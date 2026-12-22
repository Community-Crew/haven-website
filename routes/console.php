<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('app:cleanup-unused-media')->daily();

// Wipes personal data once a resident's move-out retention period
// (ResidentOffboardingService::RETENTION_DAYS) is over.
Schedule::command('app:anonymize-former-residents')->daily();

// Answers to activity sign-up questions (possibly health data) go 30 days
// after the activity.
Schedule::command('app:purge-activity-answers')->daily();

// Discord roles follow resident/member status (DiscordService). Hourly is
// soon enough after a move-out or a membership ending.
Schedule::command('app:sync-discord-roles')->hourly()->withoutOverlapping();

// A sublet's ends_on is its last day; it ends the night after.
Schedule::command('app:end-expired-sublets')->daily();

// The 1-hour post-end check-out grace period (ReservationCheckService::
// CHECK_OUT_GRACE_HOURS) needs checking well inside that hour, not once a
// day, so a miss doesn't sit unresolved for hours before an admin notices.
Schedule::command('app:auto-reject-missed-checkouts')->everyFifteenMinutes();

// Agenda exports, made ahead so there's time to print and post them:
// Sunday morning for the coming week, the 25th for the next month.
Schedule::command('app:generate-agenda-exports week')->weeklyOn(0, '09:00');
Schedule::command('app:generate-agenda-exports month')->monthlyOn(25, '09:00');

// There's no persistent queue worker process in production (QUEUE_CONNECTION
// is 'database', nothing consumes it otherwise) - this piggybacks on
// Laravel's scheduler (already cron'd, per the task above) to drain
// whatever's queued roughly once a minute instead. Fine for this app's
// current mail volume (e.g. PrivacyPolicyUpdatedMail); revisit with a real
// worker (systemd/supervisor) if queued volume grows enough that a
// once-a-minute batch isn't fast enough.
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')
    ->everyMinute()
    ->withoutOverlapping();
