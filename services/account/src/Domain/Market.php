<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

enum Market: string
{
    case UEMOA = 'uemoa';
    case EUROPE = 'europe';
    case REST_OF_WORLD = 'rest_of_world';
}
