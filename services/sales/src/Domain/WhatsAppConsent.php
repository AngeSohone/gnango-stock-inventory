<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

/** Whether the customer agreed to receive the shop's news on WhatsApp (an explicit opt-in is needed, and they can stop at any time). */
enum WhatsAppConsent: string
{
    case UNKNOWN = 'unknown'; // never asked: no marketing message
    case REQUESTED = 'requested'; // the opt-in message was sent; waiting for the answer
    case GRANTED = 'granted';
    case DECLINED = 'declined'; // answered no: never asked again
    case WITHDRAWN = 'withdrawn'; // was granted, then stopped (STOP): never messaged again
}
