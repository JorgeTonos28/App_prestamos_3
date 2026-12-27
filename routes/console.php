<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Console\Commands\SendOverdueEmails;
use App\Console\Commands\SendOverdueSms;
use App\Console\Commands\UpdateLegalLoans;
use App\Console\Commands\SendAdminLoanStatusSummary;
use App\Console\Commands\RunDailyLoanAccruals;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('tenants:run loans:send-overdue-emails')->dailyAt('08:00');
Schedule::command('tenants:run loans:send-overdue-sms')->everyMinute()->withoutOverlapping();
Schedule::command('tenants:run loans:update-legal-status')->dailyAt('07:30');
Schedule::command('tenants:run loans:send-admin-status-summary')->dailyAt('08:15');
Schedule::command('tenants:run loans:daily-accrual')->dailyAt('01:00')->withoutOverlapping();

Schedule::command('invitations:expire')->hourly()->withoutOverlapping();
Schedule::command('identity:prune-session-revocations')->hourly()->withoutOverlapping();
Schedule::command('commercial:resume-accruals')->everyMinute()->withoutOverlapping();
