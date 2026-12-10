<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('attendance:seed')->everyMinute();
Schedule::command('reports:send')->everyMinute();

Schedule::command('warehouse:sync')->dailyAt('00:00')->timezone('Africa/Nairobi')->withoutOverlapping(10);
Schedule::command('warehouse:process')->everyMinute()->withoutOverlapping(10);

Schedule::command('zkbio:sync')
    ->everyMinute()
    ->withoutOverlapping(5)    // lock expires after 5 min if command hangs
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/zkbio-sync.log'));

Schedule::command('employees:auto-deactivate')
    ->daily()
    ->appendOutputTo(storage_path('logs/employees-auto-deactivate.log'));
