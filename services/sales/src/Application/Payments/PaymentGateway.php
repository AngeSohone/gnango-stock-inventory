<?php

declare(strict_types=1);

namespace Gnango\Sales\Application\Payments;

use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\ShopProfile;

/** A payment provider: creates the checkout where the customer pays. The provider's signed webhook, never the browser, confirms it. */
interface PaymentGateway
{
    /** Whether this gateway handles the method (and is configured). */
    public function available(PaymentMethod $method): bool;

    /**
     * @throws \Gnango\Sales\Domain\PaymentUnavailable   the shop cannot take this payment
     * @throws \Gnango\Sales\Domain\PaymentProviderError the provider is unreachable or refused
     */
    public function start(Payment $payment, Order $order, ShopProfile $shop): CheckoutSession;
}
