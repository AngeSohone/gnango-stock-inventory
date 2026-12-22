<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

/** A payout account the owner typed, waiting for them to confirm it from the emailed link (only a hash of the secret is kept). */
final readonly class PendingPayout
{
    public function __construct(public string $provider, public string $accountId, public string $hash, public \DateTimeImmutable $expiresAt, public \DateTimeImmutable $submittedAt, public string $submittedBy)
    {
    }

    /** @return array{provider: string, account_hint: string, submitted_at: string, expires_at: string} */
    public function toArray(): array
    {
        return ['provider' => $this->provider, 'account_hint' => strlen($this->accountId) > 6 ? '…'.substr($this->accountId, -4) : '…', 'submitted_at' => $this->submittedAt->format(\DATE_ATOM), 'expires_at' => $this->expiresAt->format(\DATE_ATOM)];
    }
}
