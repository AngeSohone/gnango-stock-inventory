<?php

declare(strict_types=1);

namespace Gnango\Sales\Application\Payments;

use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\ShopProfile;

/** How a customer can pay this shop: PayPal and transfer when the owner gave the details, online methods when a gateway is configured and the shop's account for it is approved. */
final readonly class PaymentMethods
{
    public function __construct(private PaymentGateway $gateway)
    {
    }

    /** @return list<PaymentMethod> */
    public function for(ShopProfile $shop): array
    {
        $methods = $shop->manualMethods();
        foreach ([PaymentMethod::CARD, PaymentMethod::PAYPAL_CHECKOUT, PaymentMethod::SPI] as $method) {
            if ($this->gateway->available($method) && $this->approved($shop, $method)) {
                $methods[] = $method;
            }
        }

        return $methods;
    }

    private function approved(ShopProfile $shop, PaymentMethod $method): bool
    {
        return match ($method) {
            PaymentMethod::CARD => $shop->stripeAccountId !== null,
            PaymentMethod::SPI => $shop->spiMerchantId !== null,
            PaymentMethod::PAYPAL_CHECKOUT => $shop->paypalMerchantId !== null && in_array($shop->currency->value, ['EUR', 'USD'], true), // PayPal has no CFA franc
            default => false,
        };
    }
}
