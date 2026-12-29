<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// The host must run Laravel's scheduler every minute. Row locks and persisted
// alert markers prevent duplicate website notifications across repeated runs.
Schedule::command('tickets:check-sla')->everyMinute()->withoutOverlapping();
Schedule::command('assets:upload-held-proofs')->everyFiveMinutes()->withoutOverlapping();

Schedule::call(fn () => \App\Services\AssetPhotoFiles::deleteOld())->name('asset-photo-copies')->daily()->withoutOverlapping();

// Read notifications only; unread ones stay however old they are. --pretend counts without deleting.
Artisan::command('notifications:delete-old-read {--pretend}', function () {
    $old = fn () => DB::table('notifications')->where('read_at', '<', now()->subDays(90));
    if ($this->option('pretend')) {
        $this->info($old()->count().' read notifications are older than 90 days.');

        return;
    }
    // In parts, so a large first run does not lock the table for everyone else.
    for ($total = 0; $deleted = $old()->limit(1000)->delete(); $total += $deleted);
    $this->info("{$total} old read notifications deleted.");
})->purpose('Delete notifications that were read more than 90 days ago');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

\Illuminate\Support\Facades\Schedule::call(fn()=>app(\App\Services\TaskModuleRecurrence::class)->generate())->name('task-recurring-occurrences')->everyMinute()->withoutOverlapping();
