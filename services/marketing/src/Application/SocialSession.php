<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

/**
 * What a sign-in produced: the accounts the person administers, and `grant`, the network's user token (empty when the
 * network needs none afterwards). The grant only ever travels sealed inside the ticket.
 */
final readonly class SocialSession
{
    /** @param list<SocialOption> $options */
    public function __construct(public array $options, public string $grant = '')
    {
    }
}
