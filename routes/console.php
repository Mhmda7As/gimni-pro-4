<?php

use App\Models\Setting;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Schedule::command('slots:release-cooldowns')->everyMinute();
Schedule::command('slots:generate --days=30')->dailyAt('01:00');
Schedule::command('appointments:expire-pending-phone')
    ->dailyAt('23:55')
    ->timezone((string) config('services.whatsapp.reminder_timezone', 'Asia/Istanbul'))
    ->withoutOverlapping(5);

$remindersEnabled = false;
try {
    $remindersEnabled = Schema::hasTable('settings') && Setting::getValue('reminders_enabled', '0') === '1';
} catch (\Throwable) {
    $remindersEnabled = false;
}

if ($remindersEnabled) {
    Schedule::command('appointments:send-reminder-waves')->everyMinute()->withoutOverlapping(5);
}

$interactiveQueueEnabled = config('services.whatsapp.interactive_send_mode') === 'queue';
if ($remindersEnabled || $interactiveQueueEnabled) {
    Schedule::command('queue:work --queue=deferred,default --stop-when-empty --max-time=50 --tries=3')
        ->everyMinute()
        ->withoutOverlapping(5);
}
