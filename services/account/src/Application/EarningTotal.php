<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\Rates;

final readonly class EarningTotal
{
    public function __construct(public string $country, public string $currency, public int $rateBp, public int $payments = 0, public int $gross = 0, public int $vat = 0, public int $net = 0)
    {
    }

    public function plus(int $gross, int $vat, int $net): self
    {
        return new self($this->country, $this->currency, $this->rateBp, $this->payments + 1, $this->gross + $gross, $this->vat + $vat, $this->net + $net);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['country' => $this->country, 'currency' => $this->currency, 'vat_rate' => Rates::format($this->rateBp), 'payments' => $this->payments, 'gross' => $this->gross, 'vat' => $this->vat, 'net' => $this->net];
    }
}
