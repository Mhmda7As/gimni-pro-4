<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('slots:release-cooldowns')->everyMinute();
Schedule::command('slots:generate --days=30')->dailyAt('01:00');
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')->everyMinute()->withoutOverlapping();