<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappProcessedMessage extends Model
{
    protected $fillable = [
        'wamid',
        'phone_number',
        'status',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'processed_at' => 'datetime',
        ];
    }
}
