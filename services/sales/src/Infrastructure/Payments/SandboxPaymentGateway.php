<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure\Payments;

use Gnango\Sales\Application\Payments\CheckoutSession;
use Gnango\Sales\Application\Payments\PaymentGateway;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\ShopProfile;

/** Dev only (`PAYMENTS_SANDBOX`): the checkout is a page of the web app where the customer plays the provider and chooses "paid" or "refused". */
final readonly class SandboxPaymentGateway implements PaymentGateway
{
    public function __construct(private string $webAppUrl)
    {
    }

    public function available(PaymentMethod $method): bool
    {
        return $method->online();
    }

    public function start(Payment $payment, Order $order, ShopProfile $shop): CheckoutSession
    {
        return new CheckoutSession('sandbox_'.substr(str_replace('-', '', $payment->id), 0, 20), rtrim($this->webAppUrl, '/').'/pay/sandbox/'.$payment->id.'?t='.$order->token);
    }
}
