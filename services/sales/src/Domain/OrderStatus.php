<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

enum OrderStatus: string
{
    case CREATED = 'created'; // taken, not paid yet
    case PAID = 'paid';
    case SHIPPED = 'shipped';
    case REFUNDED = 'refunded';
}
