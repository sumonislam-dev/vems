<?php

use Illuminate\Support\Facades\Schedule;

// Needs a cron entry running `php artisan schedule:run` every minute (see docs/DEPLOYMENT.md)
Schedule::command('activitylog:clean')->monthly();

Schedule::command('vems:expiry-reminders')->dailyAt('07:00')->timezone(config('app.local_timezone'));
Schedule::command('vems:trips-needing-attention')->dailyAt('07:30')->timezone(config('app.local_timezone'));

// Vendor GPS positions for vehicles with a tracker (docs/MOBILE_APP_PLAN.md §4A.5)
Schedule::command('vems:poll-vehicle-locations')->everyMinute()->withoutOverlapping();

// Backups (spatie/laravel-backup): database + uploaded files, old copies pruned
// Mobile app tokens past their expiry (config/sanctum.php)
Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('02:30')->timezone(config('app.local_timezone'));
Schedule::command('backup:clean')->dailyAt('01:00')->timezone(config('app.local_timezone'));
Schedule::command('backup:run')->dailyAt('01:30')->timezone(config('app.local_timezone'));
Schedule::command('backup:monitor')->dailyAt('03:00')->timezone(config('app.local_timezone'));
