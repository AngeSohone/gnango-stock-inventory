<?php

declare(strict_types=1);

namespace Gnango\Sales\Application\Payments;

/** Where the customer pays: the provider's reference for it, a link, and what a QR code encodes when the provider gives one (SPI). */
final readonly class CheckoutSession
{
    public function __construct(public string $providerRef, public string $checkoutUrl, public ?string $qrPayload = null)
    {
    }
}
