<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

enum PaymentStatus: string
{
    case PENDING = 'pending';
    case CONFIRMED = 'confirmed';
    case FAILED = 'failed';
}
