<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Sales\Application\PaymentRepository;
use Gnango\Sales\Domain\Payment;

final class InMemoryPaymentRepository implements PaymentRepository
{
    /** @var array<string, Payment> */
    private array $payments = [];

    public function add(Payment $payment): void
    {
        $this->payments[$payment->id] = $payment;
    }

    public function update(Payment $payment): void
    {
        $this->payments[$payment->id] = $payment;
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Payment
    {
        $p = $this->payments[$id] ?? null;

        return $p !== null && $p->shopId === $shopId ? $p : null;
    }

    public function forOrder(string $shopId, string $orderId): array
    {
        return array_values(array_filter($this->payments, static fn (Payment $p): bool => $p->shopId === $shopId && $p->orderId === $orderId));
    }
}
