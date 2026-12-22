<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Money\Money;

/**
 * What a shop pays Gnango for its plan: recorded by an administrator when the money arrived another way (cash, transfer, mobile
 * money), or paid online by the owner and confirmed by the provider. A paid payment extends the shop's period.
 */
final class SubscriptionPayment extends AggregateRoot
{
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly Plan $plan,
        public readonly int $months,
        public readonly Money $amount,
        public readonly PaymentMethod $method,
        private PaymentStatus $status,
        public readonly \DateTimeImmutable $createdAt,
        public readonly string $createdBy,
        public readonly ?string $reference = null,
        private ?string $providerRef = null,
        private ?string $checkoutUrl = null,
        private ?\DateTimeImmutable $paidAt = null,
        private int $version = 0,
    ) {
    }

    /** An administrator records money already received. */
    public static function received(string $id, string $shopId, Plan $plan, int $months, Money $amount, PaymentMethod $method, ?string $reference, \DateTimeImmutable $now, string $by): self
    {
        self::check($plan, $months, $amount);
        $reference = $reference === null ? null : trim($reference);
        if ($reference !== null && mb_strlen($reference) > 120) {
            throw new InvalidValue('the reference is limited to 120 characters', 'reference');
        }
        $payment = new self($id, $shopId, $plan, $months, $amount, $method, PaymentStatus::PENDING, $now, $by, $reference === '' ? null : $reference);
        $payment->paid($now);

        return $payment;
    }

    /** The owner starts paying online; the provider confirms it later. */
    public static function online(string $id, string $shopId, Plan $plan, int $months, Money $amount, PaymentMethod $method, \DateTimeImmutable $now, string $by): self
    {
        if (!$method->online()) {
            throw new InvalidValue('online payments go through SPI or Stripe', 'method');
        }
        self::check($plan, $months, $amount);

        return new self($id, $shopId, $plan, $months, $amount, $method, PaymentStatus::PENDING, $now, $by);
    }

    public static function restore(string $id, string $shopId, Plan $plan, int $months, Money $amount, PaymentMethod $method, PaymentStatus $status, \DateTimeImmutable $createdAt, string $createdBy, ?string $reference, ?string $providerRef, ?string $checkoutUrl, ?\DateTimeImmutable $paidAt, int $version): self
    {
        return new self($id, $shopId, $plan, $months, $amount, $method, $status, $createdAt, $createdBy, $reference, $providerRef, $checkoutUrl, $paidAt, $version);
    }

    private static function check(Plan $plan, int $months, Money $amount): void
    {
        if ($plan === Plan::STARTER) {
            throw new InvalidValue('the Starter demo is free', 'plan');
        }
        if ($months < 1 || $months > 24) {
            throw new InvalidValue('pay for 1 to 24 months', 'months');
        }
        if ($amount->amount <= 0) {
            throw new InvalidValue('the amount must be positive', 'amount');
        }
    }

    public function status(): PaymentStatus
    {
        return $this->status;
    }

    public function providerRef(): ?string
    {
        return $this->providerRef;
    }

    public function checkoutUrl(): ?string
    {
        return $this->checkoutUrl;
    }

    public function paidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function started(string $providerRef, string $checkoutUrl): void
    {
        $this->providerRef = $providerRef;
        $this->checkoutUrl = $checkoutUrl;
    }

    /** The provider says it is paid. False when it already was (a webhook can arrive twice). */
    public function confirm(\DateTimeImmutable $now): bool
    {
        if ($this->status === PaymentStatus::PAID) {
            return false;
        }
        if ($this->status === PaymentStatus::FAILED) {
            throw new PaymentFailed('this payment failed: start a new one');
        }
        $this->paid($now);

        return true;
    }

    public function fail(): void
    {
        if ($this->status === PaymentStatus::PENDING) {
            $this->status = PaymentStatus::FAILED;
            ++$this->version;
        }
    }

    private function paid(\DateTimeImmutable $now): void
    {
        $this->status = PaymentStatus::PAID;
        $this->paidAt = $now;
        ++$this->version;
        $this->record(new SubscriptionPaid($this->shopId, $this->id, $this->version, $this->plan, $this->months, $this->amount, $this->method));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'plan' => $this->plan->value,
            'months' => $this->months,
            'amount' => $this->amount->toArray(),
            'method' => $this->method->value,
            'status' => $this->status->value,
            'reference' => $this->reference,
            'checkout_url' => $this->status === PaymentStatus::PENDING ? $this->checkoutUrl : null,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'paid_at' => $this->paidAt?->format(\DATE_ATOM),
        ];
    }
}
