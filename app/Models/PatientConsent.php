<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PatientConsent extends Model
{
    public const UPDATED_AT = null; // Append-only table: no updated_at column

    protected $fillable = [
        'patient_id',
        'wa_id',
        'declared_name',
        'consent_type',
        'consent_channel',
        'recorded_by_user_id',
        'paper_ref',
        'policy_version',
        'policy_text_hash',
        'policy_url',
        'status',
        'inbound_reply_wamid',
        'outbound_prompt_wamid',
        'reply_action',
        'reply_title',
        'meta_timestamp',
        'consented_at',
    ];

    protected function casts(): array
    {
        return [
            'meta_timestamp' => 'datetime',
            'consented_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('PatientConsent records are append-only and cannot be updated.');
        });

        static::deleting(function (): void {
            throw new LogicException('PatientConsent records are append-only and cannot be deleted.');
        });
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
