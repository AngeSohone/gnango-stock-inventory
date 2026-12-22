<?php

declare(strict_types=1);

namespace Gnango\Kernel\Messaging;

/** The periodic jobs of the service (possibly none), as the container found them. */
final readonly class PeriodicJobs
{
    /** @param iterable<PeriodicJob> $jobs */
    public function __construct(private iterable $jobs)
    {
    }

    /** @return list<PeriodicJob> */
    public function all(): array
    {
        return array_values([...$this->jobs]);
    }
}
