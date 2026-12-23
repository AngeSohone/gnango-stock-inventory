<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Kernel\Error\VersionConflict;
use Gnango\Sales\Application\PaymentRepository;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentStatus;

final class InMemoryPaymentRepository implements PaymentRepository
{
    /** @var array<string, Payment> */
    private array $payments = [];
    /** @var array<string, int> */
    private array $stored = [];

    public function add(Payment $payment): void
    {
        $this->payments[$payment->id] = $payment;
        $this->stored[$payment->id] = $payment->version;
    }

    public function save(Payment $payment): void
    {
        if (($this->stored[$payment->id] ?? null) !== $payment->version) {
            throw new VersionConflict('the payment was modified by someone else');
        }
        $this->stored[$payment->id] = ++$payment->version;
    }

    public function get(string $shopId, string $id, bool $lock = false): ?Payment
    {
        $p = $this->payments[$id] ?? null;

        return $p !== null && $p->shopId === $shopId ? $p : null;
    }

    public function forOrder(string $shopId, string $orderId): array
    {
        $found = array_values(array_filter($this->payments, static fn (Payment $p): bool => $p->shopId === $shopId && $p->orderId === $orderId));
        usort($found, static fn (Payment $a, Payment $b): int => $a->id <=> $b->id);

        return $found;
    }

    public function search(string $shopId, ?PaymentStatus $status, ?string $after, int $limit): array
    {
        $found = array_values(array_filter($this->payments, static fn (Payment $p): bool => $p->shopId === $shopId && ($status === null || $p->status === $status) && ($after === null || $p->id < $after)));
        usort($found, static fn (Payment $a, Payment $b): int => $b->id <=> $a->id);

        return array_slice($found, 0, $limit);
    }
}
