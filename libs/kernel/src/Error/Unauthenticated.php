<?php

declare(strict_types=1);

namespace Gnango\Kernel\Error;

/** No valid access token: the bearer token is missing, expired or not issued for this API. */
final class Unauthenticated extends DomainError
{
    public function code(): string
    {
        return 'UNAUTHENTICATED';
    }

    public function status(): int
    {
        return 401;
    }
}
