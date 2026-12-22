<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

enum IntegrationEnvironment: string
{
    case SANDBOX = 'sandbox';
    case PRODUCTION = 'production';
}
