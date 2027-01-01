<?php

namespace App\Enums;

enum WaNotifyStatus: string
{
    case None = 'none';
    case Sent = 'sent';
    case Failed = 'failed';
    case NotifiedByPhone = 'notified_by_phone';
}
