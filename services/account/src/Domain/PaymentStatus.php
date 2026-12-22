<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

enum PaymentStatus: string
{
    case PENDING = 'pending'; // online payment started, waiting for the provider
    case PAID = 'paid';
    case FAILED = 'failed';
}
