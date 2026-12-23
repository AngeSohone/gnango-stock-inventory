<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Money;

/** A way the customer pays an order: online (SPI, card, PayPal), directly to the owner (PayPal, transfer) or in the shop. */
final class Payment extends AggregateRoot
{
    public function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $orderId,
        public readonly PaymentMethod $method,
        public readonly Money $amount,
        public readonly \DateTimeImmutable $createdAt,
        public PaymentStatus $status = PaymentStatus::PENDING,
        public ?string $providerRef = null,
        public ?string $checkoutUrl = null,
        public ?string $qrPayload = null, // what the payment QR code encodes, when the provider gives one (SPI)
        public ?\DateTimeImmutable $confirmedAt = null,
        public ?string $failureReason = null,
        public int $version = 1,
    ) {
    }

    public static function online(Order $order, PaymentMethod $method, \DateTimeImmutable $now): self
    {
        if (!$method->online()) {
            throw new SalesError('choose an online payment method', 'INVALID_PAYMENT_METHOD');
        }

        return new self(Ids::new(), $order->shopId, $order->id, $method, $order->total(), $now);
    }

    /**
     * The customer will pay the owner directly (PayPal, bank): pending until the owner confirms. Like any payment it has a link and a
     * QR code: the PayPal.me link with the amount, the SEPA transfer QR (EPC) of a euro IBAN, else the order page that shows the details.
     */
    public static function manual(Order $order, PaymentMethod $method, \DateTimeImmutable $now, ShopProfile $shop, string $pageUrl): self
    {
        if (!$method->manual()) {
            throw new SalesError('choose PayPal or bank transfer', 'INVALID_PAYMENT_METHOD');
        }
        $payment = new self(Ids::new(), $order->shopId, $order->id, $method, $order->total(), $now);
        [$link, $qr] = ManualCheckout::of($shop->manualPayments, $method, $order, $pageUrl);
        $payment->started($order->number, $link, $qr); // the reference the customer writes on their payment

        return $payment;
    }

    public static function inShop(Order $order, PaymentMethod $method, \DateTimeImmutable $now): self
    {
        if (!$method->inShop()) {
            throw new SalesError('choose cash or mobile money', 'INVALID_PAYMENT_METHOD');
        }
        $payment = new self(Ids::new(), $order->shopId, $order->id, $method, $order->total(), $now);
        $payment->confirm($now);

        return $payment;
    }

    public function started(string $providerRef, string $checkoutUrl, ?string $qrPayload = null): void
    {
        [$this->providerRef, $this->checkoutUrl] = [mb_substr($providerRef, 0, 100), mb_substr($checkoutUrl, 0, 500)];
        $this->qrPayload = $qrPayload === null || $qrPayload === '' ? null : mb_substr($qrPayload, 0, 1000);
    }

    public function pending(): bool
    {
        return $this->status === PaymentStatus::PENDING;
    }

    public function confirm(\DateTimeImmutable $now): void
    {
        if ($this->status !== PaymentStatus::PENDING) {
            throw new InvalidOrderState("the payment is already {$this->status->value}", [], 'INVALID_PAYMENT_STATE');
        }
        [$this->status, $this->confirmedAt] = [PaymentStatus::CONFIRMED, $now];
        $this->record(new SalesEvent(SalesEvent::PAYMENT_CONFIRMED, $this->id, $this->shopId, [
            'order_id' => $this->orderId, 'method' => $this->method->value, 'amount' => $this->amount->toArray(),
        ], $this->version + 1));
    }

    public function fail(string $reason): void
    {
        if ($this->status !== PaymentStatus::PENDING) {
            throw new InvalidOrderState("the payment is already {$this->status->value}", [], 'INVALID_PAYMENT_STATE');
        }
        [$this->status, $this->failureReason] = [PaymentStatus::FAILED, mb_substr($reason, 0, 200)];
    }
}
