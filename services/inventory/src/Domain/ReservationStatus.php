<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

enum ReservationStatus: string
{
    case ACTIVE = 'active'; // units held, the order is being paid
    case CONFIRMED = 'confirmed'; // paid: the units left the stock (sale)
    case RELEASED = 'released'; // order cancelled
    case EXPIRED = 'expired'; // not paid in time
    case REFUSED = 'refused'; // not enough stock when the order was placed: nothing held
}
