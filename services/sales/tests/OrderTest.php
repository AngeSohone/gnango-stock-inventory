<?php

declare(strict_types=1);

namespace Gnango\Sales\Tests;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\DeliveryAddress;
use Gnango\Sales\Domain\DeliveryOption;
use Gnango\Sales\Domain\InvalidOrderState;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderLine;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\ShopProfile;
use PHPUnit\Framework\TestCase;

final class OrderTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-05T10:00:00+00:00');
    }

    private function line(string $variant = 'v1', int $qty = 2, int $price = 15000, string $currency = 'XOF', int $tax = 0): OrderLine
    {
        return new OrderLine($variant, strtoupper($variant), 'Wax', $qty, Money::of($price, $currency), $tax);
    }

    /** @param list<OrderLine>|null $lines */
    private function order(?array $lines = null, ?DeliveryAddress $delivery = null, ?Money $fee = null, int $deliveryTax = 0): Order
    {
        return Order::create(self::SHOP, 'C-000001', Channel::STORE, Buyer::of('Awa', '+221 77 000 00 00'), $lines ?? [$this->line()], Currency::XOF, $this->now, null, null, $delivery, $fee, DeliveryOption::STANDARD, $deliveryTax);
    }

    public function testTheTotalAddsUpTheLinesAndTheDeliveryAndTheVatIsInsideIt(): void
    {
        $order = $this->order([$this->line('v1', 2, 15000, 'XOF', 1800), $this->line('v2', 1, 500, 'XOF', 1800)], null, Money::of(1000, 'XOF'), 1800);
        self::assertSame([30500, 31500], [$order->subtotal()->amount, $order->total()->amount]);
        // the VAT is summed line by line: 30000 x 18 / 118 = 4576.27 -> 4576, 500 -> 76.27 -> 76, delivery 1000 -> 152.54 -> 153
        self::assertSame(4576 + 76 + 153, $order->tax()->amount);
        self::assertSame(OrderStatus::CREATED, $order->status());
        self::assertSame('sales.order.created.v1', $order->pullEvents()[0]->type());
    }

    public function testBadOrdersAreRefused(): void
    {
        $bad = [[], [$this->line('v1'), $this->line('v1')], [$this->line('v1', 0)], [$this->line('v1', 1000)], [$this->line('v1', 1, 100, 'EUR')]];
        foreach ($bad as $lines) {
            try {
                $this->order($lines);
                self::fail('expected InvalidValue');
            } catch (InvalidValue) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheLifecycleIsCreatedPaidShippedRefunded(): void
    {
        $order = $this->order(null, DeliveryAddress::of('Rue 12, Medina', 'Dakar', 'sn'));
        $order->pullEvents();
        $order->markPaid(PaymentMethod::MOBILE_MONEY, '2026-000001', $this->now);
        self::assertSame([OrderStatus::PAID, '2026-000001'], [$order->status(), $order->receiptNumber()]);
        self::assertTrue($order->ship('Colissimo', 'AB123', 'https://track.example/AB123', $this->now));
        self::assertFalse($order->ship('Colissimo', 'AB123', 'https://track.example/AB123', $this->now), 'a second click changes nothing');
        self::assertSame(OrderStatus::SHIPPED, $order->status());
        $order->refund('goods returned', $this->now);
        self::assertSame(OrderStatus::REFUNDED, $order->status());
        self::assertSame(['sales.order.paid.v1', 'sales.order.shipped.v1', 'sales.order.refunded.v1'], array_map(static fn ($e): string => $e->type(), $order->pullEvents()));
        self::assertSame(4, $order->version());
    }

    public function testTransitionsOutOfOrderAreRefused(): void
    {
        $steps = [
            'pay twice' => function (Order $o): void {
                $o->markPaid(PaymentMethod::CASH, 'r1', $this->now);
                $o->markPaid(PaymentMethod::CASH, 'r2', $this->now);
            },
            'ship unpaid' => function (Order $o): void { $o->ship('DHL', 'X', null, $this->now); },
            'refund unpaid' => function (Order $o): void { $o->refund('x', $this->now); },
            'refund twice' => function (Order $o): void {
                $o->markPaid(PaymentMethod::CASH, 'r1', $this->now);
                $o->refund('x', $this->now);
                $o->refund('x', $this->now);
            },
            'pay a refunded order' => function (Order $o): void {
                $o->markPaid(PaymentMethod::CASH, 'r1', $this->now);
                $o->refund('x', $this->now);
                $o->markPaid(PaymentMethod::CASH, 'r2', $this->now);
            },
        ];
        foreach ($steps as $name => $step) {
            try {
                $step($this->order(null, DeliveryAddress::of('Rue 12', 'Dakar')));
                self::fail("{$name} should be refused");
            } catch (InvalidOrderState $e) {
                self::assertSame(409, $e->status(), $name);
            }
        }
    }

    public function testShippingNeedsAnAddressAndATrackingCodeAndAnHttpsLink(): void
    {
        $noAddress = $this->order();
        $noAddress->markPaid(PaymentMethod::CASH, 'r1', $this->now);
        $delivered = $this->order(null, DeliveryAddress::of('Rue 12', 'Dakar'));
        $delivered->markPaid(PaymentMethod::CASH, 'r1', $this->now);
        foreach ([[$noAddress, 'DHL', 'X', null], [$delivered, '', 'X', null], [$delivered, 'DHL', '', null], [$delivered, 'DHL', 'X', 'http://insecure']] as [$order, $carrier, $code, $url]) {
            try {
                $order->ship($carrier, $code, $url, $this->now);
                self::fail('expected InvalidValue');
            } catch (InvalidValue) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testBuyerAndAddressAreValidated(): void
    {
        self::assertSame('+221770000000', Buyer::of('Awa', '+221 77 000 00 00')->phone);
        foreach ([['', '+221770000000', null], ['Awa', 'abc', null], ['Awa', '+221770000000', 'not-an-email']] as [$name, $phone, $email]) {
            try {
                Buyer::of($name, $phone, $email);
                self::fail('expected InvalidValue');
            } catch (InvalidValue) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(InvalidValue::class);
        DeliveryAddress::of('ab', 'Dakar');
    }

    public function testDeliveryFeeIsTheShopsAndExpressIsNeverFree(): void
    {
        $shop = new ShopProfile(self::SHOP, 'Awa', Currency::XOF, 0, 1000, 20000, 2500);
        self::assertSame(1000, $shop->deliveryFeeFor(Money::of(5000, 'XOF'), DeliveryOption::STANDARD)?->amount);
        self::assertNull($shop->deliveryFeeFor(Money::of(20000, 'XOF'), DeliveryOption::STANDARD), 'free from the threshold');
        self::assertSame(2500, $shop->deliveryFeeFor(Money::of(99999, 'XOF'), DeliveryOption::EXPRESS)?->amount);
        $this->expectException(InvalidValue::class);
        (new ShopProfile(self::SHOP, 'Awa', Currency::XOF))->deliveryFeeFor(Money::of(1, 'XOF'), DeliveryOption::EXPRESS);
    }
}
