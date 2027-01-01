<?php

namespace App\Console\Commands;

use App\Enums\BookingSource;
use App\Enums\ConsentState;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\TimeSlot;
use App\Services\AuditLoggerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ExpirePendingPhoneBookingsCommand extends Command
{
    protected $signature = 'appointments:expire-pending-phone';

    protected $description = 'Remove unconsented phone bookings at end of appointment day without sending WhatsApp messages.';

    public function handle(): int
    {
        $tz = (string) config('services.whatsapp.reminder_timezone', 'Asia/Istanbul');
        $today = now($tz)->toDateString();

        $lock = Cache::lock("expire_pending_phone:{$today}", 120);
        if (!$lock->get()) {
            return self::SUCCESS;
        }

        try {
            $candidateIds = Appointment::query()
                ->where('booking_source', BookingSource::Phone->value)
                ->where('consent_state', ConsentState::PendingCheckin->value)
                ->where('status', 'scheduled')
                ->where('appointment_date', '<=', $today . ' 23:59:59')
                ->pluck('id');

            $expiredCount = 0;

            foreach ($candidateIds as $appointmentId) {
                $didExpire = DB::transaction(function () use ($appointmentId) {
                    $appointment = Appointment::lockForUpdate()->find($appointmentId);
                    if (
                        !$appointment
                        || $appointment->booking_source !== BookingSource::Phone->value
                        || $appointment->consent_state !== ConsentState::PendingCheckin->value
                        || $appointment->status !== 'scheduled'
                    ) {
                        return false;
                    }

                    $patientId = $appointment->patient_id;
                    $slotId = $appointment->time_slot_id;

                    if ($slotId) {
                        $slot = TimeSlot::lockForUpdate()->find($slotId);
                        if ($slot) {
                            $hasOtherActive = Appointment::where('time_slot_id', $slot->id)
                                ->where('id', '!=', $appointment->id)
                                ->where('status', 'scheduled')
                                ->exists();

                            if (!$hasOtherActive) {
                                $slot->update([
                                    'status'       => 'available',
                                    'available_at' => null,
                                ]);
                            }
                        }
                    }

                    $appointment->forceDelete();

                    $patient = Patient::withTrashed()->lockForUpdate()->find($patientId);
                    if (
                        $patient
                        && !$patient->kvkk_accepted
                        && Appointment::withTrashed()->where('patient_id', $patient->id)->count() === 0
                        && PatientConsent::where('patient_id', $patient->id)->count() === 0
                    ) {
                        $patient->forceDelete();
                    }

                    return true;
                });

                if ($didExpire) {
                    $expiredCount++;
                }
            }

            if ($expiredCount > 0) {
                AuditLoggerService::log(
                    'expired_unconsented_phone_bookings',
                    new Appointment(),
                    null,
                    [
                        'date'  => $today,
                        'count' => $expiredCount,
                    ],
                    null
                );
            }

            $this->info("Expired {$expiredCount} unconsented phone bookings for <= {$today}.");
            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
