<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Appointment extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'patient_id',
        'provider_id',
        'time_slot_id',
        'appointment_date',
        'start_time',
        'status',
        'booking_source',
        'consent_state',
        'patient_consent_id',
        'id_verified_at',
        'checked_in_at',
        'checked_in_by_user_id',
        'wa_notify_status',
        'wa_notify_type',
        'wa_notify_wamid',
        'payment_amount',
        'is_archived',
        'notes',
        'staff_comment',
    ];

    protected function casts(): array
    {
        return [
            'appointment_date' => 'date',
            'payment_amount' => 'decimal:2',
            'is_archived' => 'boolean',
            'id_verified_at' => 'datetime',
            'checked_in_at' => 'datetime',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    public function timeSlot(): BelongsTo
    {
        return $this->belongsTo(TimeSlot::class);
    }

    public function patientConsent(): BelongsTo
    {
        return $this->belongsTo(PatientConsent::class);
    }

    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by_user_id');
    }
}