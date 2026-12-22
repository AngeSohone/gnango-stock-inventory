<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\DomainError;

final class IntegrationIncomplete extends DomainError
{
    /** @param list<string> $missing */
    public function __construct(string $message, private readonly array $missing)
    {
        parent::__construct($message);
    }

    public function code(): string
    {
        return 'INTEGRATION_INCOMPLETE';
    }

    public function details(): array
    {
        return ['missing' => implode(',', $this->missing)];
    }
}
