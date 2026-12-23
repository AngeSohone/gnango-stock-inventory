<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Marketing\Domain\Channel;

/** The publisher of each channel, null when the platform has none configured. */
final readonly class Publishers
{
    /** @param array<string, ?SocialPublisher> $byChannel */
    public function __construct(private array $byChannel)
    {
    }

    public function get(Channel $channel): ?SocialPublisher
    {
        return $this->byChannel[$channel->value] ?? null;
    }
}
