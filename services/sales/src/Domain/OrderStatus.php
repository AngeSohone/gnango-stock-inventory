<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

enum OrderStatus: string
{
    case PENDING = 'pending';
    case PAID = 'paid';
    case CANCELLED = 'cancelled';
}
