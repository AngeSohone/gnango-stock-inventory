<?php

declare(strict_types=1);

namespace Gnango\Sales\Tests;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Domain\InvalidOrderState;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderLine;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\PaymentMethod;
use PHPUnit\Framework\TestCase;

final class OrderTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-05T10:00:00+00:00');
    }

    private function line(string $variant = 'v1', int $qty = 2, int $price = 15000, string $currency = 'XOF'): OrderLine
    {
        return new OrderLine($variant, strtoupper($variant), 'Wax', $qty, Money::of($price, $currency));
    }

    public function testTheTotalAddsUpTheLines(): void
    {
        $order = Order::place(self::SHOP, [$this->line('v1', 2, 15000), $this->line('v2', 1, 500)], $this->now, null);
        self::assertSame(['amount' => 30500, 'currency' => 'XOF'], $order->total()->toArray());
        self::assertSame(OrderStatus::PENDING, $order->status());
    }

    public function testBadOrdersAreRefused(): void
    {
        $bad = [
            [],
            [$this->line('v1'), $this->line('v1')],
            [$this->line('v1', 0)],
            [$this->line('v1', 10000)],
            [$this->line('v1'), $this->line('v2', 1, 100, 'EUR')],
        ];
        foreach ($bad as $lines) {
            try {
                Order::place(self::SHOP, $lines, $this->now, null);
                self::fail('expected InvalidValue');
            } catch (InvalidValue) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPayingRecordsTheEventOnceAndALockedStateIsFinal(): void
    {
        $order = Order::place(self::SHOP, [$this->line()], $this->now, null);
        $order->pay(PaymentMethod::CASH, $this->now);
        $events = $order->pullEvents();
        self::assertSame('sales.order.paid.v1', $events[0]->type());
        self::assertSame(['variant_id' => 'v1', 'sku' => 'V1', 'quantity' => 2], $events[0]->data()['lines'][0]);
        foreach ([fn () => $order->pay(PaymentMethod::CARD, $this->now), fn () => $order->cancel()] as $again) {
            try {
                $again();
                self::fail('expected InvalidOrderState');
            } catch (InvalidOrderState $e) {
                self::assertSame(409, $e->status());
            }
        }
    }

    public function testAPendingOrderCanBeCancelledButNotThenPaid(): void
    {
        $order = Order::place(self::SHOP, [$this->line()], $this->now, null);
        $order->cancel();
        self::assertSame('sales.order.cancelled.v1', $order->pullEvents()[0]->type());
        $this->expectException(InvalidOrderState::class);
        $order->pay(PaymentMethod::CASH, $this->now);
    }
}
