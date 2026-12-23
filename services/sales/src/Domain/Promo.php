<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Money\Money;

/** A running sale on a product: Soldes d'hiver, Black Friday... */
final readonly class Promo
{
    public function __construct(public int $percent, public ?string $label = null, public ?\DateTimeImmutable $endsAt = null)
    {
    }

    /** The price less the sale, rounded half to even like the Python service. */
    public function apply(Money $price): Money
    {
        $cut = $price->amount * (100 - $this->percent);
        $whole = intdiv($cut, 100);
        $rest = $cut % 100;
        if ($rest > 50 || ($rest === 50 && $whole % 2 === 1)) {
            ++$whole;
        }

        return new Money($whole, $price->currency);
    }
}
