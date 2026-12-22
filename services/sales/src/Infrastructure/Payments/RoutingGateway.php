<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure\Payments;

use Gnango\Sales\Application\Payments\CheckoutSession;
use Gnango\Sales\Application\Payments\PaymentGateway;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\PaymentUnavailable;
use Gnango\Sales\Domain\ShopProfile;

/** One gateway per online method; a method without a configured gateway is simply not offered. */
final readonly class RoutingGateway implements PaymentGateway
{
    /** @param iterable<PaymentGateway> $gateways */
    public function __construct(private iterable $gateways)
    {
    }

    public function available(PaymentMethod $method): bool
    {
        return $this->for($method) !== null;
    }

    public function start(Payment $payment, Order $order, ShopProfile $shop): CheckoutSession
    {
        return ($this->for($payment->method) ?? throw new PaymentUnavailable("{$payment->method->value} payments are not available"))->start($payment, $order, $shop);
    }

    private function for(PaymentMethod $method): ?PaymentGateway
    {
        foreach ($this->gateways as $gateway) {
            if ($gateway->available($method)) {
                return $gateway;
            }
        }

        return null;
    }
}
