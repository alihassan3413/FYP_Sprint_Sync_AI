<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('assistant:prune')->dailyAt('03:15')->withoutOverlapping();
Schedule::command('attachments:prune')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('meetings:transcribe-completed')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('billing:dispatch-approved-invoices')->everyMinute()->withoutOverlapping();
Schedule::command('billing:generate-recurring-invoices')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('billing:process-recurring-invoices')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('billing:send-owner-reminders')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('expenses:generate-recurring')->hourly()->withoutOverlapping();
Schedule::command('people:prune-team-imports')->hourly()->withoutOverlapping();
Schedule::command('time:stop-abandoned-timers')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('time:health-check')->hourly()->withoutOverlapping();
