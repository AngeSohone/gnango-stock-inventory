<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\DomainError;

final class InvalidIntegration extends DomainError
{
    public function __construct(string $message, private readonly ?string $field = null)
    {
        parent::__construct($message);
    }

    public function code(): string
    {
        return 'INVALID_INTEGRATION_SETTING';
    }

    public function details(): array
    {
        return $this->field === null ? [] : ['field' => $this->field];
    }
}
