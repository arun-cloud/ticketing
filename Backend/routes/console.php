<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Refresh the license from the remote status channel once a day. Requires the
// server cron entry:  * * * * * php /path/artisan schedule:run
Schedule::command('license:heartbeat')->daily()->withoutOverlapping();
