<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Automatically void unsubmitted/draft WFH Daily Activity Logs once each employee's scheduled Time Out has passed.
Schedule::command('wfh:void-missed-logs')
    ->everyFifteenMinutes()
    ->timezone('Asia/Manila');
