<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Periodic tasks (OEO's): create the ones that are due (the tasks' lists also do it when opened, so it works without
// cron too). With cron: `php artisan schedule:run` every minute, or `php artisan schedule:work`.
Artisan::command('tasks:generate', function () {
    \App\Services\TaskSchedule::generateDue(true);
    $this->info('Periodic tasks checked.');
})->purpose('Create the periodic tasks that are due');
\Illuminate\Support\Facades\Schedule::command('tasks:generate')->everyFiveMinutes();
