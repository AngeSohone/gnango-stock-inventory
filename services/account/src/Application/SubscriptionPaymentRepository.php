<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\SubscriptionPayment;

interface SubscriptionPaymentRepository
{
    public function add(SubscriptionPayment $payment): void;

    public function get(string $id, bool $lock = false): ?SubscriptionPayment;

    public function save(SubscriptionPayment $payment): void;

    /** @return list<SubscriptionPayment> newest first */
    public function forShop(string $shopId): array;

    /**
     * Money actually received in `[from, until)`, by the day it was paid: asked as the system, across shops.
     *
     * @return list<SubscriptionPayment>
     */
    public function paidBetween(\DateTimeImmutable $from, \DateTimeImmutable $until): array;
}
