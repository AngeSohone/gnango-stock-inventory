<?php

declare(strict_types=1);

namespace Gnango\Sales\Application\Payments;

use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\ShopProfile;

/**
 * How a customer can pay this shop: allowed for the shop (plan, approved payouts, not blocked) and supported by a configured gateway,
 * plus PayPal and bank transfer when the owner gave the details (their own money: no gateway).
 */
final readonly class PaymentMethods
{
    public function __construct(private PaymentGateway $gateway)
    {
    }

    /** @return list<PaymentMethod> */
    public function for(ShopProfile $shop, \DateTimeImmutable $now): array
    {
        $online = array_values(array_filter($shop->onlineMethods($now), fn (PaymentMethod $m): bool => $this->gateway->available($m)));
        $manual = $shop->manualMethods($now);
        if ($shop->paypalCheckoutOpen($now) && $this->gateway->available(PaymentMethod::PAYPAL_CHECKOUT)) {
            $online[] = PaymentMethod::PAYPAL_CHECKOUT; // connected PayPal: confirmed by PayPal, replaces the manual one
            $manual = array_values(array_filter($manual, static fn (PaymentMethod $m): bool => $m !== PaymentMethod::PAYPAL));
        }

        return [...$online, ...$manual];
    }
}
