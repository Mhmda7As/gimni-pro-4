<?php

namespace App\Console\Commands;

use App\Enums\ConsentState;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Appointment;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SendReminderWavesCommand extends Command
{
    protected $signature = 'appointments:send-reminder-waves';

    protected $description = 'Dispatch deferred WhatsApp reminders for active KVKK-verified appointments according to configured daily waves.';

    public function handle(): int
    {
        if (Setting::getValue('reminders_enabled', '0') !== '1') {
            return self::SUCCESS;
        }

        $wavesRaw = json_decode(Setting::getValue('reminder_wave_times', '[]'), true);
        if (!is_array($wavesRaw) || $wavesRaw === []) {
            return self::SUCCESS;
        }

        $waves = array_values(array_unique(array_filter($wavesRaw, fn ($t) => is_string($t) && preg_match('/^\d{2}:\d{2}$/', $t) === 1)));
        sort($waves);

        if ($waves === []) {
            return self::SUCCESS;
        }

        $tz = (string) config('services.whatsapp.reminder_timezone', 'Asia/Istanbul');
        $now = now($tz);
        $today = $now->toDateString();

        $activeWaveIndex = null;
        foreach ($waves as $idx => $waveTime) {
            $waveStart = Carbon::createFromFormat('Y-m-d H:i', "{$today} {$waveTime}", $tz);
            $graceEnd = $waveStart->copy()->addMinutes(5);

            if ($now->gte($waveStart) && $now->lt($graceEnd)) {
                $activeWaveIndex = $idx;
                break;
            }
        }

        if ($activeWaveIndex === null) {
            return self::SUCCESS;
        }

        $activeWave = $waves[$activeWaveIndex];
        $doneKey = "reminder_wave_done:{$today}:{$activeWave}";
        if (Cache::has($doneKey)) {
            return self::SUCCESS;
        }

        $lock = Cache::lock("reminder_wave_lock:{$today}:{$activeWave}", 60);
        if (!$lock->get()) {
            return self::SUCCESS;
        }

        try {
            if (Cache::has($doneKey)) {
                return self::SUCCESS;
            }

            $waveStartTime = $activeWave . ':00';
            $nowTime = $now->format('H:i:s');
            $windowStart = $nowTime > $waveStartTime ? $nowTime : $waveStartTime;

            $isLastWave = $activeWaveIndex === (count($waves) - 1);
            $windowEnd = $isLastWave ? '23:59:59' : ($waves[$activeWaveIndex + 1] . ':00');

            $query = Appointment::with('patient')
                ->whereBetween('appointment_date', [$today, $today . ' 23:59:59'])
                ->where('status', 'scheduled')
                ->whereIn('consent_state', [
                    ConsentState::VerifiedDigital->value,
                    ConsentState::VerifiedPaper->value,
                ])
                ->where('start_time', '>=', $windowStart);

            if ($isLastWave) {
                $query->where('start_time', '<=', $windowEnd);
            } else {
                $query->where('start_time', '<', $windowEnd);
            }

            $appointments = $query->orderBy('start_time')->get();
            $dispatched = 0;

            foreach ($appointments as $apt) {
                $phone = preg_replace('/\D+/', '', (string) ($apt->patient?->phone_number ?? ''));
                if ($phone === '' || str_starts_with((string) ($apt->patient?->phone_number ?? ''), 'WALKIN-') || preg_match('/^\d{8,20}$/', $phone) !== 1) {
                    continue;
                }

                $dedupKey = "reminder_sent:{$apt->id}:{$today}:{$apt->start_time}";
                $dedupCacheKey = 'reminder_wave_sent:' . hash('sha256', $dedupKey);
                if (!Cache::add($dedupCacheKey, true, now()->addHours(48))) {
                    continue;
                }

                SendWhatsAppMessageJob::dispatch(
                    [
                        'kind'           => 'reminder_wave',
                        'appointment_id' => $apt->id,
                        'expected_date'  => $today,
                        'expected_time'  => substr((string) $apt->start_time, 0, 5),
                    ],
                    $dedupKey
                )->onQueue('deferred')->afterCommit();

                $dispatched++;
            }

            Cache::put($doneKey, true, now()->addHours(36));
            $this->info("Dispatched {$dispatched} reminders for wave {$activeWave}.");

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
