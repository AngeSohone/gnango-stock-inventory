<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Messaging\PeriodicJob;

/** Periodic job (every minute): the scheduled posts whose time has come. */
final readonly class PublishDuePosts implements PeriodicJob
{
    public function __construct(private SocialSpace $space)
    {
    }

    public function intervalSeconds(): int
    {
        return 60;
    }

    public function __invoke(): int
    {
        return $this->space->publishDue();
    }
}
