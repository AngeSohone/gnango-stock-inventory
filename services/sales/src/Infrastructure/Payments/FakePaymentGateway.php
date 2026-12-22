<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure\Payments;

use Gnango\Sales\Application\Payments\CheckoutSession;
use Gnango\Sales\Application\Payments\PaymentGateway;
use Gnango\Sales\Application\Payments\PayPalApi;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\ShopProfile;

/** Tests: every online method is available and "starts" with predictable references; PayPal's API answers from what the test sets. */
final class FakePaymentGateway implements PaymentGateway, PayPalApi
{
    /** @var array<string, mixed> what a PayPal capture answers */
    public array $captureAnswer = [];
    public bool $webhookGenuine = true;
    /** @var list<string> */
    public array $captured = [];

    public function available(PaymentMethod $method): bool
    {
        return $method->online();
    }

    public function start(Payment $payment, Order $order, ShopProfile $shop): CheckoutSession
    {
        $ref = match ($payment->method) {
            PaymentMethod::CARD => 'cs_test_',
            PaymentMethod::PAYPAL_CHECKOUT => 'PP-',
            default => 'spi-',
        }.$payment->id;

        return new CheckoutSession($ref, 'https://pay.example/'.$ref, $payment->method === PaymentMethod::SPI ? 'SPI|'.$ref : null);
    }

    public function capture(string $paypalOrderId, string $merchantId): array
    {
        $this->captured[] = $paypalOrderId;

        return $this->captureAnswer;
    }

    public function verifyWebhook(array $headers, array $event): bool
    {
        return $this->webhookGenuine;
    }
}
