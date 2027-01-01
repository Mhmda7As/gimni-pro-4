<?php

namespace App\Services;

use App\Enums\BookingSource;
use App\Enums\ConsentChannel;
use App\Enums\ConsentState;
use App\Enums\WaNotifyStatus;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\Setting;
use App\Models\TimeSlot;
use DomainException;
use Illuminate\Support\Facades\DB;

class BookingService
{
    /**
     * Check if the patient already has an active upcoming appointment in the given specialty.
     */
    public function getActiveSpecialtyAppointment(int $patientId, int$specialtyId): ?Appointment
    {
        $today = now()->toDateString();$nowTime = now()->format('H:i:s');

        return Appointment::with('provider')
            ->where('patient_id', $patientId)
            ->where('status', 'scheduled')
            ->whereHas('provider', fn ($q) => $q->where('specialty_id',$specialtyId))
            ->where(function ($q) use ($today,$nowTime) {
                $q->where('appointment_date', '>', $today . ' 23:59:59')
                  ->orWhere(function ($sub) use ($today, $nowTime) {
                      $sub->whereBetween('appointment_date', [$today, $today . ' 23:59:59'])
                          ->where('start_time', '>=', $nowTime);
                  });
            })
            ->orderBy('appointment_date')
            ->orderBy('start_time')
            ->first();
    }

    public function bookDeskPaperSlot(
        int $patientId,
        int $timeSlotId,
        string $declaredName,
        ?string $waId,
        string $policyVersion,
        string $policyTextHash,
        string $policyUrl,
        ?int $actorUserId = null,
        ?string $staffComment = null
    ): Appointment {
        return $this->bookSlot(
            $patientId,
            $timeSlotId,
            'حجز حضوري من الاستقبال',
            $actorUserId,
            BookingSource::DeskInPerson,
            false,
            null,
            $staffComment,
            [
                'declared_name' => $declaredName,
                'wa_id' => $waId,
                'policy_version' => $policyVersion,
                'policy_text_hash' => $policyTextHash,
                'policy_url' => $policyUrl,
            ]
        );
    }

    /**
     * Atomically book a time slot for a patient with row-level locking.
     *
     * @param array{declared_name: string, wa_id: ?string, policy_version: string, policy_text_hash: string, policy_url: string}|null $paperConsent
     */
    public function bookSlot(
        int $patientId,
        int $timeSlotId,
        ?string $notes = null,
        ?int $actorUserId = null,
        BookingSource $source = BookingSource::Whatsapp,
        bool $allowPendingConsent = false,
        ?int $patientConsentId = null,
        ?string $staffComment = null,
        ?array $paperConsent = null
    ): Appointment {
        // 1. Check global booking switch
        if (Setting::getValue('global_booking_enabled', '1') !== '1') {
            throw new DomainException('Booking is currently disabled globally.');
        }

        if ($paperConsent !== null && $source !== BookingSource::DeskInPerson) {
            throw new DomainException('Paper consent can only be used for desk in-person bookings.');
        }

        if ($allowPendingConsent && $source !== BookingSource::Phone) {
            throw new DomainException('Pending consent is only allowed for phone bookings.');
        }

        return DB::transaction(function () use (
            $patientId,
            $timeSlotId,
            $notes,
            $actorUserId,
            $source,
            $allowPendingConsent,
            $patientConsentId,
            $staffComment,
            $paperConsent
        ) {
            $patient = Patient::lockForUpdate()->findOrFail($patientId);

            // 2. Verify patient ban & KVKK consent boundary
            if ($patient->isCurrentlyBanned()) {
                throw new DomainException('Patient is currently banned from booking.');
            }

            $consentState = ConsentState::PendingCheckin;
            $resolvedConsentId = null;

            if (!$allowPendingConsent && $paperConsent === null) {
                if (!$patientConsentId) {
                    throw new DomainException('Active accepted KVKK consent record is required before booking.');
                }

                $consent = PatientConsent::where('id', $patientConsentId)
                    ->where('patient_id', $patient->id)
                    ->where('status', 'accepted')
                    ->first();

                if (!$consent) {
                    throw new DomainException('Valid accepted KVKK consent record not found for this patient.');
                }

                $latestSameScope = PatientConsent::where('patient_id', $patient->id)
                    ->where('consent_type', $consent->consent_type)
                    ->where('policy_version', $consent->policy_version)
                    ->where('declared_name', $consent->declared_name)
                    ->orderByDesc('consented_at')
                    ->orderByDesc('id')
                    ->first();

                if (!$latestSameScope || $latestSameScope->status !== 'accepted') {
                    throw new DomainException('KVKK consent is no longer active for this patient.');
                }

                $resolvedConsentId = $consent->id;
                $consentState = $consent->consent_channel === ConsentChannel::DeskPaper->value
                    ? ConsentState::VerifiedPaper
                    : ConsentState::VerifiedDigital;
            }

            // 3. Lock the TimeSlot row to prevent double-booking under high concurrency
            $slot = TimeSlot::with('provider.specialty')
                ->lockForUpdate()
                ->findOrFail($timeSlotId);

            if (!$slot->provider || !$slot->provider->is_active) {
                throw new DomainException('Selected provider is inactive.');
            }

            if (!$slot->provider->specialty || !$slot->provider->specialty->is_booking_enabled) {
                throw new DomainException('Booking is disabled for this specialty.');
            }

            // 3.5 Enforce one active appointment per specialty per patient
            $existingActive = $this->getActiveSpecialtyAppointment($patient->id,
                (int) $slot->provider->specialty_id
            );

            if ($existingActive) {
                $docName =$existingActive->provider?->name ?? '';
                $dateStr =$existingActive->appointment_date->toDateString();
                $timeStr = substr($existingActive->start_time, 0, 5);
                throw new DomainException(
                    "لديك موعد نشط مسبقاً في هذا القسم مع د. {$docName} بتاريخ {$dateStr} الساعة {$timeStr}. لا يمكنك حجز موعد آخر في نفس القسم قبل انتهاء أو إلغاء موعدك الحالي."
                );
            }

            // 4. Validate slot availability (either 'available' or expired 'cooldown')
            $isAvailable =$slot->status === 'available';
            $isCooldownExpired =$slot->status === 'cooldown'
                && $slot->available_at !== null
                && $slot->available_at->lte(now());

            if (!$isAvailable && !$isCooldownExpired) {
                throw new DomainException('This time slot is no longer available.');
            }

            // 5. Prevent booking past slots
            $slotDateTime = $slot->date->copy()->setTimeFromTimeString($slot->start_time);
            if ($slotDateTime->isPast()) {
                throw new DomainException('Cannot book a time slot in the past.');
            }

            // 6. Update slot to booked
            $slot->update([
                'status' => 'booked',
                'available_at' => null,
            ]);

            // 7. Create appointment record
            $isDeskInPerson = $source === BookingSource::DeskInPerson;
            $appointment = Appointment::create([
                'patient_id' => $patient->id,
                'provider_id' => $slot->provider_id,
                'time_slot_id' => $slot->id,
                'appointment_date' => $slot->date->toDateString(),
                'start_time' => $slot->start_time,
                'status' => 'scheduled',
                'booking_source' => $source->value,
                'consent_state' => $consentState->value,
                'patient_consent_id' => $resolvedConsentId,
                'id_verified_at' => $isDeskInPerson && !$allowPendingConsent ? now() : null,
                'checked_in_at' => $isDeskInPerson && !$allowPendingConsent ? now() : null,
                'checked_in_by_user_id' => $isDeskInPerson && !$allowPendingConsent ? $actorUserId : null,
                'wa_notify_status' => WaNotifyStatus::None->value,
                'payment_amount' => 0.00,
                'is_archived' => false,
                'notes' => $notes,
                'staff_comment' => $staffComment !== null ? mb_substr(trim($staffComment), 0, 255) : null,
            ]);

            if ($paperConsent !== null) {
                $consent = PatientConsent::create([
                    'patient_id'          => $patient->id,
                    'wa_id'               => $paperConsent['wa_id'],
                    'declared_name'       => $paperConsent['declared_name'],
                    'consent_type'        => 'kvkk',
                    'consent_channel'     => ConsentChannel::DeskPaper->value,
                    'recorded_by_user_id' => $actorUserId,
                    'paper_ref'           => sprintf(
                        'KVKK-%s-A%05d',
                        $appointment->appointment_date->toDateString(),
                        $appointment->id
                    ),
                    'policy_version'      => $paperConsent['policy_version'],
                    'policy_text_hash'    => $paperConsent['policy_text_hash'],
                    'policy_url'          => $paperConsent['policy_url'],
                    'status'              => 'accepted',
                    'inbound_reply_wamid' => null,
                    'consented_at'        => now('UTC'),
                ]);

                $patient->update([
                    'last_registered_name' => $paperConsent['declared_name'],
                    'kvkk_accepted'        => true,
                ]);

                $appointment->update([
                    'consent_state'      => ConsentState::VerifiedPaper->value,
                    'patient_consent_id' => $consent->id,
                ]);
            }

            AuditLoggerService::log(
                'appointment_booked',
                $appointment,
                null,
                $appointment->toArray(),$actorUserId
            );

            return $appointment;
        });
    }

    /**
     * Cancel an appointment and place its time slot into a 10-minute cooldown.
     */
    public function cancelAppointment(
        int $appointmentId,
        ?string $reason = null,
        ?int $actorUserId = null
    ): Appointment {
        return DB::transaction(function () use ($appointmentId, $reason,$actorUserId) {
            $appointment = Appointment::lockForUpdate()->findOrFail($appointmentId);

            if ($appointment->appointment_date->lt(now()->startOfDay())) {
                throw new DomainException('Cannot cancel a past-date appointment.');
            }

            if ($appointment->status !== 'scheduled') {
                throw new DomainException('Only scheduled appointments can be cancelled.');
            }

            $oldValues = $appointment->toArray();$cooldownMinutes = (int) Setting::getValue('cancellation_cooldown_minutes', 10);

            $appointment->update([
                'status' => 'cancelled',
            ]);

            if ($appointment->time_slot_id) {
                $slot = TimeSlot::lockForUpdate()->find($appointment->time_slot_id);
                if ($slot) {$slot->update([
                        'status' => 'cooldown',
                        'available_at' => now()->addMinutes($cooldownMinutes),
                    ]);
                }
            }

            $newValues = $appointment->fresh()->toArray();
            if ($reason !== null && trim($reason) !== '') {
                $newValues['cancel_reason'] = mb_substr(trim($reason), 0, 250);
            }

            AuditLoggerService::log(
                'appointment_cancelled',
                $appointment,
                $oldValues,
                $newValues,
                $actorUserId
            );

            return $appointment;
        });
    }

    /**
     * Mark an appointment as no-show and enforce automatic ban threshold.
     */
    public function markAsNoShow(int $appointmentId, ?int $actorUserId = null): Appointment
    {
        return DB::transaction(function () use ($appointmentId,$actorUserId) {
            $appointment = Appointment::lockForUpdate()->findOrFail($appointmentId);

            if ($appointment->appointment_date->lt(now()->startOfDay())) {
                throw new DomainException('Cannot cancel a past-date appointment.');
            }

            if ($appointment->status !== 'scheduled') {
                throw new DomainException('Only scheduled appointments can be marked as no-show.');
            }

            $oldValues =$appointment->toArray();

            $appointment->update([
                'status' => 'no_show',
            ]);

            $patient = Patient::lockForUpdate()->findOrFail($appointment->patient_id);
            $newNoShowCount =$patient->no_show_count + 1;

            $banLimit = (int) Setting::getValue('auto_ban_no_show_limit', 3);$banDays = (int) Setting::getValue('auto_ban_days', 30);

            $patientUpdate = [
                'no_show_count' => $newNoShowCount,
            ];

            if ($newNoShowCount >=$banLimit && !$patient->isCurrentlyBanned()) {$patientUpdate['is_banned'] = true;
                $patientUpdate['banned_until'] = $banDays > 0 ? now()->addDays($banDays) : null;
            }

            $patient->update($patientUpdate);

            AuditLoggerService::log(
                'appointment_no_show',
                $appointment,$oldValues,
                [
                    'appointment' => $appointment->fresh()->toArray(),
                    'patient_no_show_count' => $patient->no_show_count,
                    'patient_is_banned' => $patient->is_banned,
                    'patient_banned_until' => $patient->banned_until?->toDateTimeString(),
                ],
                $actorUserId
            );

            return $appointment;
        });
    }
}