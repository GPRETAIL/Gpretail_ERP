<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// An on-prem server that took its identity from its cloud never calls Vynerix admin (see LocalNodeRegistration).
$talksToVynerixAdmin = fn () => ! \App\Models\PlatformActivation::current()?->managed_by_cloud;
Schedule::command('platform:sync')->everyFiveMinutes()->withoutOverlapping()->when($talksToVynerixAdmin);
// On-prem server only: keep the cloud about 15 s behind (bills up, cloud writes and staff accounts down, heartbeat).
Schedule::command('sync:cycle')->everyFifteenSeconds()->withoutOverlapping(5)->when(fn () => config('sync.node_role') === 'local');

Schedule::command('platform:notifications-sync')->everyMinute()->withoutOverlapping()->when($talksToVynerixAdmin);

Schedule::command('security:purge-plaintext-snapshots --encrypt')->dailyAt('03:15')->withoutOverlapping();

// Drafts purchase orders for items at or below their reorder level; buyers review and approve.
Schedule::command('purchase-orders:generate')->dailyAt('02:30')->withoutOverlapping();

// Loyalty points past their expiry date leave balances; customers whose points expire in a week get a reminder.
Schedule::command('loyalty:expire')->dailyAt('01:30')->timezone(config('app.business_timezone'))->withoutOverlapping();

// Catches up any bill or payment whose voucher could not be posted when it was saved.
Schedule::command('accounting:post')->dailyAt('02:45')->withoutOverlapping();

// HRMS: closes yesterday's attendance (absent / holiday / weekly off), and credits the new year's leave on 1 January.
Schedule::command('hr:close-attendance')->dailyAt('00:20')->timezone(config('app.business_timezone'))->withoutOverlapping();
Schedule::command('hr:apply-movements')->dailyAt('00:10')->timezone(config('app.business_timezone'))->withoutOverlapping();
Schedule::command('hr:relieve-employees')->dailyAt('00:15')->timezone(config('app.business_timezone'))->withoutOverlapping();
Schedule::command('hr:lock-tax-declarations')->dailyAt('00:20')->timezone(config('app.business_timezone'))->withoutOverlapping();
Schedule::command('hr:allocate-leave')->yearlyOn(1, 1, '00:40')->timezone(config('app.business_timezone'))->withoutOverlapping();

// Backup Center > Storage & Schedule: each store's scheduled backup runs here when it is due (no separate trigger needed).
Artisan::command('backups:run-scheduled {--store= : Only this store id}', function () {
    $result = app(\App\Services\Backup\ScheduledBackupRunner::class)->run($this->option('store') ? (int) $this->option('store') : null);
    $ran = collect($result['results'])->where('ran', true);
    $this->info(($result['skipped'] ?? null) ?: "Checked {$result['checked']} store(s); ran {$ran->count()} backup(s).");
})->purpose('Run the Backup Center scheduled backups that are due');
Schedule::command('backups:run-scheduled')->everyFifteenMinutes()->withoutOverlapping(120);

// The whole database in one file each night, and a copy outside the server when that is set up. A failed run is in the
// log, so ops:error-alerts tells the admins.
Artisan::command('backups:nightly-copy', function () {
    try {
        $copy = app(\App\Services\Backup\NightlyCopy::class)->run();
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error('Nightly database copy failed: '.$e->getMessage());
        $this->error($e->getMessage());

        return 1;
    }
    $this->info('Database copied to '.basename($copy['file']).($copy['offsite'] ? ' and to the outside storage.' : '. No outside storage is set up, so it is only on this server.'));

    return 0;
})->purpose('Copy the whole database to one file, and outside the server when that is set up');
Schedule::command('backups:nightly-copy')->dailyAt('01:10')->timezone(config('app.business_timezone'))->withoutOverlapping(120)
    ->when(fn () => config('backup.nightly.enabled'));

// Settings > Scheduler: scheduled report emails (each schedule's own time, in the business time zone).
Schedule::command('reports:run-scheduled')->everyFiveMinutes()->withoutOverlapping(30);

// Lets /api/health report whether the server cron (schedule:run every minute) is running.
Schedule::call(fn () => Cache::put('ops:scheduler-heartbeat', now()->timestamp, 600))->everyMinute()->name('ops:heartbeat');

// New server errors and screen crashes in the logs alert the admins (bell, plus email when OPS_ALERT_EMAIL is set).
Schedule::command('ops:error-alerts')->everyTenMinutes()->withoutOverlapping();
