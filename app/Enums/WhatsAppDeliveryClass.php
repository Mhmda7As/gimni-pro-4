<?php

namespace App\Enums;

enum WhatsAppDeliveryClass: string
{
    case DirectInteractive = 'direct_interactive';
    case DeferredFifo = 'deferred_fifo';
}
