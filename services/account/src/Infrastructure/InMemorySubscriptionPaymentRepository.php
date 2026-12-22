<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Gnango\Account\Application\SubscriptionPaymentRepository;
use Gnango\Account\Domain\PaymentStatus;
use Gnango\Account\Domain\SubscriptionPayment;

final class InMemorySubscriptionPaymentRepository implements SubscriptionPaymentRepository
{
    /** @var array<string, SubscriptionPayment> */
    private array $payments = [];

    public function add(SubscriptionPayment $payment): void
    {
        $this->payments[$payment->id] = $payment;
    }

    public function get(string $id, bool $lock = false): ?SubscriptionPayment
    {
        return $this->payments[$id] ?? null;
    }

    public function save(SubscriptionPayment $payment): void
    {
        $this->payments[$payment->id] = $payment;
    }

    public function forShop(string $shopId): array
    {
        $found = array_values(array_filter($this->payments, static fn (SubscriptionPayment $p): bool => $p->shopId === $shopId));
        usort($found, static fn (SubscriptionPayment $a, SubscriptionPayment $b): int => $b->createdAt <=> $a->createdAt);

        return $found;
    }

    public function paidBetween(\DateTimeImmutable $from, \DateTimeImmutable $until): array
    {
        $found = array_values(array_filter($this->payments, static fn (SubscriptionPayment $p): bool => $p->status() === PaymentStatus::PAID && $p->paidAt() !== null && $p->paidAt() >= $from && $p->paidAt() < $until));
        usort($found, static fn (SubscriptionPayment $a, SubscriptionPayment $b): int => $a->paidAt() <=> $b->paidAt());

        return $found;
    }
}
