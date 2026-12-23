<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\DomainError;

/** The shop's plan does not include this option (the analysis belongs to the Business plan). */
final class FeatureNotInPlan extends DomainError
{
    public function __construct(string $message, private readonly string $feature)
    {
        parent::__construct($message);
    }

    public function code(): string
    {
        return 'PLAN_FEATURE_REQUIRED';
    }

    public function status(): int
    {
        return 403;
    }

    public function details(): array
    {
        return ['feature' => $this->feature];
    }
}
