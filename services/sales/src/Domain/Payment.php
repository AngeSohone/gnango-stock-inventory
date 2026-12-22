<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Id\Ids;
use Gnango\Kernel\Money\Money;

/** An attempt to pay an order through a provider (card, PayPal checkout, SPI): pending until the provider's signed webhook says otherwise. */
final class Payment
{
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $orderId,
        public readonly PaymentMethod $method,
        public readonly Money $amount,
        public readonly \DateTimeImmutable $createdAt,
        private PaymentStatus $status,
        private ?string $providerRef,
        private ?string $checkoutUrl,
        private ?string $qrPayload,
        private ?\DateTimeImmutable $confirmedAt,
        private ?string $failureReason,
        private int $version,
    ) {
    }

    public static function online(Order $order, PaymentMethod $method, \DateTimeImmutable $now): self
    {
        if (!$method->online()) {
            throw new InvalidValue('choose an online payment method', 'payment_method');
        }

        return new self(Ids::new(), $order->shopId, $order->id, $method, $order->total(), $now, PaymentStatus::PENDING, null, null, null, null, null, 1);
    }

    public static function restore(
        string $id,
        string $shopId,
        string $orderId,
        PaymentMethod $method,
        Money $amount,
        \DateTimeImmutable $createdAt,
        PaymentStatus $status,
        ?string $providerRef,
        ?string $checkoutUrl,
        ?string $qrPayload,
        ?\DateTimeImmutable $confirmedAt,
        ?string $failureReason,
        int $version,
    ): self {
        return new self($id, $shopId, $orderId, $method, $amount, $createdAt, $status, $providerRef, $checkoutUrl, $qrPayload, $confirmedAt, $failureReason, $version);
    }

    /** The provider created the checkout. */
    public function started(string $providerRef, string $checkoutUrl, ?string $qrPayload = null): void
    {
        [$this->providerRef, $this->checkoutUrl, $this->qrPayload] = [mb_substr($providerRef, 0, 100), mb_substr($checkoutUrl, 0, 500), $qrPayload === null ? null : mb_substr($qrPayload, 0, 1000)];
    }

    public function confirm(\DateTimeImmutable $now): void
    {
        $this->mustBePending();
        [$this->status, $this->confirmedAt] = [PaymentStatus::CONFIRMED, $now];
        ++$this->version;
    }

    public function fail(string $reason): void
    {
        $this->mustBePending();
        [$this->status, $this->failureReason] = [PaymentStatus::FAILED, mb_substr($reason, 0, 200)];
        ++$this->version;
    }

    public function status(): PaymentStatus
    {
        return $this->status;
    }

    public function pending(): bool
    {
        return $this->status === PaymentStatus::PENDING;
    }

    public function providerRef(): ?string
    {
        return $this->providerRef;
    }

    public function checkoutUrl(): ?string
    {
        return $this->checkoutUrl;
    }

    public function qrPayload(): ?string
    {
        return $this->qrPayload;
    }

    public function confirmedAt(): ?\DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    public function failureReason(): ?string
    {
        return $this->failureReason;
    }

    public function version(): int
    {
        return $this->version;
    }

    private function mustBePending(): void
    {
        if ($this->status !== PaymentStatus::PENDING) {
            throw new InvalidOrderState("the payment is already {$this->status->value}");
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->orderId,
            'method' => $this->method->value,
            'amount' => $this->amount->toArray(),
            'status' => $this->status->value,
            'checkout_url' => $this->checkoutUrl,
            'qr_payload' => $this->qrPayload,
            'failure_reason' => $this->failureReason,
            'confirmed_at' => $this->confirmedAt?->format(\DATE_ATOM),
        ];
    }
}
