<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

final readonly class Suspension
{
    public function __construct(public SuspensionReason $reason, public \DateTimeImmutable $since, public string $by, public ?string $note = null)
    {
    }

    /** @return array{reason: string, since: string, note: string|null} */
    public function toArray(): array
    {
        return ['reason' => $this->reason->value, 'since' => $this->since->format(\DATE_ATOM), 'note' => $this->note];
    }
}
