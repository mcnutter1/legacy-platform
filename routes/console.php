<?php

use App\Support\Heartbeat;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Schedule;

$beat = fn (Event $e, string $task) => $e->before(fn () => Heartbeat::start($task))
    ->onSuccess(fn () => Heartbeat::finish($task, true))->onFailure(fn () => Heartbeat::finish($task, false));

// Bounded workers by priority; overlap locks make each queue effectively continuous without a daemon.
$beat(Schedule::command('legacy:work interactive')->everyMinute()->withoutOverlapping(3)->runInBackground(), 'work:interactive');
$beat(Schedule::command('legacy:work bulk')->everyMinute()->withoutOverlapping(4)->runInBackground(), 'work:bulk');
$beat(Schedule::command('legacy:tick outbox')->everyMinute()->withoutOverlapping(2), 'tick:outbox');
$beat(Schedule::command('legacy:tick notify')->everyTwoMinutes()->withoutOverlapping(3), 'tick:notify');
$beat(Schedule::command('legacy:tick property_taxes')->everyFiveMinutes()->withoutOverlapping(10), 'tick:property_taxes');
// Action-item notifications: hourly so new items reach people the same day; dedup keeps it to one per stage.
$beat(Schedule::command('legacy:tick alerts')->hourlyAt(15)->timezone('America/New_York')->withoutOverlapping(30), 'tick:alerts');
$beat(Schedule::command('legacy:tick equity_vesting')->hourlyAt(20)->withoutOverlapping(30), 'tick:equity_vesting');
// Asset value estimates (no-op until ASSET_AI_VALUATION_ENABLED): assets not valued in the last 30 days, once a day.
$beat(Schedule::command('legacy:tick asset_values')->dailyAt('06:20')->withoutOverlapping(30), 'tick:asset_values');
$beat(Schedule::command('legacy:tick filings')->dailyAt('05:50')->timezone('America/New_York')->withoutOverlapping(30), 'tick:filings');
$beat(Schedule::command('legacy:tick prune')->dailyAt('03:40')->withoutOverlapping(30), 'tick:prune');
$beat(Schedule::command('legacy:tick integrations')->everyFiveMinutes()->withoutOverlapping(10), 'tick:integrations');
// Emailed imports (no-op until INBOUND_MAIL_QUEUE_URL is set): drain the SES notification queue.
$beat(Schedule::command('legacy:tick inbound')->everyMinute()->withoutOverlapping(3)->runInBackground()
    ->when(fn () => \App\Services\Inbound\InboundStore::configured() && config('legacy.inbound.driver') === 's3'), 'tick:inbound');
// Confidential columns: seal anything written in the clear by importers since the last pass.
$beat(Schedule::command('legacy:seal-fields')->hourlyAt(35)->withoutOverlapping(30), 'seal-fields');
// Offsite snapshots (no-ops until BACKUP_S3_BUCKET is set): hourly, verified daily, restore-drilled weekly.
$backups = fn () => \App\Services\Backup\BackupService::configured();
$beat(Schedule::command('legacy:backup run')->hourlyAt(5)->withoutOverlapping(55)->when($backups), 'backup:run');
$beat(Schedule::command('legacy:backup verify')->dailyAt('04:30')->withoutOverlapping(60)->when($backups), 'backup:verify');
$beat(Schedule::command('legacy:backup drill')->weeklyOn(0, '05:10')->withoutOverlapping(120)->when($backups), 'backup:drill');
