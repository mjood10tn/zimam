<?php

use Illuminate\Support\Facades\Schedule;

// zimam-panel-scheduler.timer runs schedule:run every minute (§7.1).
Schedule::command('zimam:sample-metrics')->everyMinute();
// Timer runs of backup plans have no panel job to follow (R05-D9).
Schedule::command('zimam:sync-backup-runs')->everyMinute();
// An automatic patch has no panel job to follow either (R07-D10).
Schedule::command('zimam:sync-auto-patch')->everyFiveMinutes();
// A backup stays restorable while it exists on its destination.
// It waits up to 35 s for each unreachable plan, so it has its own time, away
// from the midnight prunes and the 03:30 checks (the scheduler unit stops at 10 minutes).
Schedule::command('zimam:sync-backup-lists')->dailyAt('04:30');
Schedule::command('zimam:prune-metrics')->daily();
Schedule::command('zimam:prune-history')->daily();
Schedule::command('zimam:prune-cache')->daily();
Schedule::command('zimam:run-security-checks')->dailyAt('03:30');
