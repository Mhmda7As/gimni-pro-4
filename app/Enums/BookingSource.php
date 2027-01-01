<?php

namespace App\Enums;

enum BookingSource: string
{
    case Whatsapp = 'whatsapp';
    case DeskInPerson = 'desk_in_person';
    case Phone = 'phone';
}
