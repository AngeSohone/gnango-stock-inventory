<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

enum CountStatus: string
{
    case OPEN = 'open';
    case VALIDATED = 'validated';
    case CANCELLED = 'cancelled';
}
