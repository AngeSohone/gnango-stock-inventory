<?php

declare(strict_types=1);

namespace Gnango\Sales\Tests;

use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\ConsentSource;
use Gnango\Sales\Domain\Customer;
use Gnango\Sales\Domain\InvalidOrderState;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderLine;
use Gnango\Sales\Domain\OrderStatus;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\Phone;
use Gnango\Sales\Domain\Rate;
use Gnango\Sales\Domain\Review;
use Gnango\Sales\Domain\Sale;
use Gnango\Sales\Domain\SalesError;
use Gnango\Sales\Domain\WhatsAppConsent;
use PHPUnit\Framework\TestCase;

final class DomainTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const V1 = '0192e3a0-0000-7000-8000-0000000000b1';
    private const PRODUCT = '0192e3a0-0000-7000-8000-0000000000d1';

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-05T10:00:00+00:00');
    }

    private function order(int $quantity = 2, int $taxBp = 1800): Order
    {
        return Order::place(
            self::SHOP, 'C-000001', Channel::WEB, new Buyer('0192e3a0-0000-7000-8000-0000000000f1', 'Awa Diop', '+221770000000'),
            [new OrderLine(self::V1, self::PRODUCT, 'Pagne', $quantity, Money::of(15000, 'XOF'), $taxBp)], Currency::XOF, $this->now,
        );
    }

    /** @return list<string> */
    private function types(Order $order): array
    {
        return array_map(static fn ($e): string => $e->type(), $order->pullEvents());
    }

    public function testAnOrderIsPlacedHeldThenPaidAndItsVatIsInsideThePrice(): void
    {
        $order = $this->order();
        self::assertSame([OrderStatus::PLACED, 30000, 4576], [$order->status, $order->total()->amount, $order->tax()->amount]);
        self::assertSame(['sales.order.placed.v1'], $this->types($order));
        self::assertFalse($order->canPay($this->now), 'not before the stock is held');

        $order->stockHeld($this->now->add(new \DateInterval('PT20M')));
        self::assertTrue($order->canPay($this->now));
        self::assertFalse($order->canPay($this->now->add(new \DateInterval('PT21M'))), 'the hold ran out');

        $order->markPaid($this->now);
        self::assertSame(['sales.order.paid.v1'], $this->types($order));
        $this->expectException(InvalidOrderState::class);
        $order->markPaid($this->now);
    }

    public function testAnOrderRefusedForStockCannotBePaid(): void
    {
        $order = $this->order();
        $order->stockRefused([['variant_id' => self::V1, 'requested' => 2, 'available' => 1]]);
        self::assertSame([OrderStatus::OUT_OF_STOCK, 1], [$order->status, count($order->shortages)]);
        $this->expectException(InvalidOrderState::class);
        $order->markPaid($this->now);
    }

    public function testAnOverdueOrderExpiresAndAnExpiredOneCannotBeCancelled(): void
    {
        $order = $this->order();
        $order->pullEvents();
        $later = $this->now->add(new \DateInterval('PT30M'));
        self::assertTrue($order->isOverdue($later));
        $order->expire($later);
        self::assertSame([OrderStatus::EXPIRED, ['sales.order.cancelled.v1']], [$order->status, $this->types($order)]);
        $this->expectException(InvalidOrderState::class);
        $order->cancel();
    }

    public function testAHoldIsOnlyExtendedForward(): void
    {
        $order = $this->order();
        $order->stockHeld($this->now->add(new \DateInterval('PT20M')));
        $order->pullEvents();
        self::assertFalse($order->extendHold($this->now->add(new \DateInterval('PT5M'))));
        self::assertTrue($order->extendHold($this->now->add(new \DateInterval('PT48H'))));
        self::assertSame(['sales.order.hold-extended.v1'], $this->types($order));
    }

    public function testASaleComesFromAPaidOrderOnly(): void
    {
        $order = $this->order();
        $payment = Payment::online($order, PaymentMethod::SPI, $this->now);
        try {
            Sale::of($order, $payment, '2026-000001');
            self::fail('an unpaid order makes no sale');
        } catch (InvalidOrderState) {
            self::addToAssertionCount(1);
        }
        $order->markPaid($this->now);
        $payment->confirm($this->now);
        $sale = Sale::of($order, $payment, '2026-000001');
        self::assertSame([30000, 4576, '2026-000001'], [$sale->total->amount, $sale->tax()->amount, $sale->receiptNumber]);
    }

    public function testAnOrderNeedsLinesInOneCurrency(): void
    {
        $this->expectException(SalesError::class);
        Order::place(self::SHOP, 'C-2', Channel::WEB, new Buyer('c', 'A', '+221770000000'), [new OrderLine(self::V1, null, 'x', 1, Money::of(10, 'EUR'))], Currency::XOF, $this->now);
    }

    public function testWhatsAppConsentIsAskedOnceAndRefusalsStick(): void
    {
        $customer = Customer::create(self::SHOP, '+221770000000', 'Awa', $this->now);
        self::assertFalse($customer->canReceiveWhatsAppMarketing());
        $customer->requestWhatsAppConsent($this->now);
        self::assertSame(WhatsAppConsent::REQUESTED, $customer->consent);

        self::assertTrue($customer->refuseWhatsApp($this->now));
        self::assertSame(WhatsAppConsent::DECLINED, $customer->consent);
        self::assertFalse($customer->canBeAskedForWhatsApp());
        try {
            $customer->agreeWhatsApp(ConsentSource::SHOP, $this->now);
            self::fail('a shop cannot override a refusal');
        } catch (SalesError $e) {
            self::assertSame('CONSENT_REFUSED', $e->code());
        }
        self::assertTrue($customer->agreeWhatsApp(ConsentSource::CHECKOUT, $this->now), 'their own act brings them back');
        self::assertTrue($customer->canReceiveWhatsAppMarketing());
        self::assertTrue($customer->refuseWhatsApp($this->now, stop: true));
        self::assertSame(WhatsAppConsent::WITHDRAWN, $customer->consent);
    }

    public function testTheSamePhoneIsTheSamePersonAcrossShops(): void
    {
        $a = Customer::create(self::SHOP, '+221770000000', 'Awa', $this->now);
        $b = Customer::create('0192e3a0-0000-7000-8000-0000000000a2', '+221770000000', 'Awa D.', $this->now);
        self::assertSame($a->personId(), $b->personId());
        self::assertNotSame($a->id, $b->id);
    }

    public function testAReviewNeedsAPaidOrderAndAProductOfTheOrder(): void
    {
        $order = $this->order();
        try {
            Review::write($order, self::PRODUCT, 5, 'Super', $this->now);
            self::fail('unpaid');
        } catch (SalesError $e) {
            self::assertSame('ORDER_NOT_PAID', $e->code());
        }
        $order->markPaid($this->now);
        $review = Review::write($order, self::PRODUCT, 5, ' Super ', $this->now);
        self::assertSame(5, $review->rating);
        self::assertSame('Awa D.', Review::publicName('Awa Diop'));
        $this->expectException(SalesError::class);
        Review::write($order, self::PRODUCT, 6, null, $this->now);
    }

    public function testPhonesAreNormalisedAndMasked(): void
    {
        self::assertSame('+221770000000', Phone::normalise('77 000 00 00', 'SN'));
        self::assertSame('+221770000000', Phone::normalise('+221 77 000 00 00', null));
        self::assertSame('+33612345678', Phone::normalise('06 12 34 56 78', 'FR'));
        $masked = Phone::mask('+221770000000');
        self::assertStringStartsWith('+221', $masked);
        self::assertStringNotContainsString('770000000', $masked);
        $this->expectException(SalesError::class);
        Phone::normalise('abc', 'SN');
    }

    public function testVatRatesAreWrittenAndParsedInBasisPoints(): void
    {
        self::assertSame([1800, 1925, 0, 10000], [Rate::parse('18.00'), Rate::parse(19.25), Rate::parse('x'), Rate::parse(250)]);
        self::assertSame(['18.00', '19.25', '0'], [Rate::format(1800), Rate::format(1925), Rate::format(0)]);
        self::assertSame([4576, 0, 0], [Rate::vatIncluded(30000, 1800), Rate::vatIncluded(30000, 0), Rate::vatIncluded(0, 1800)]);
    }
}
