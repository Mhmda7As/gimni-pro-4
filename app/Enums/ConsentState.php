<?php

namespace App\Enums;

enum ConsentState: string
{
    case VerifiedDigital = 'verified_digital';
    case VerifiedPaper = 'verified_paper';
    case PendingCheckin = 'pending_checkin';
    case Declined = 'declined';
}
