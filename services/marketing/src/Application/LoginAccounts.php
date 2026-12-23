<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

final readonly class LoginAccounts
{
    /** @param list<SocialOption> $options */
    public function __construct(public string $ticket, public string $provider, public array $options)
    {
    }
}
