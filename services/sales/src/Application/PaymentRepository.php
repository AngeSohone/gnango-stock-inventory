<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentStatus;

interface PaymentRepository
{
    public function add(Payment $payment): void;

    /** @throws \Gnango\Kernel\Error\VersionConflict modified by someone else */
    public function save(Payment $payment): void;

    public function get(string $shopId, string $id, bool $lock = false): ?Payment;

    /** @return list<Payment> oldest first */
    public function forOrder(string $shopId, string $orderId): array;

    /** @return list<Payment> newest first */
    public function search(string $shopId, ?PaymentStatus $status, ?string $after, int $limit): array;
}
