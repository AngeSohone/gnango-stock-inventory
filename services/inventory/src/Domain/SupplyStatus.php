<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

enum SupplyStatus: string
{
    case DRAFT = 'draft';
    case ORDERED = 'ordered';
    case PARTIALLY_RECEIVED = 'partially_received';
    case RECEIVED = 'received';
    case CANCELLED = 'cancelled';
}
