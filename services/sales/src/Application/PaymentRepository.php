<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\Payment;

interface PaymentRepository
{
    public function add(Payment $payment): void;

    /** Writes status, provider data and version. */
    public function update(Payment $payment): void;

    public function get(string $shopId, string $id, bool $lock = false): ?Payment;

    /** @return list<Payment> oldest first */
    public function forOrder(string $shopId, string $orderId): array;
}
