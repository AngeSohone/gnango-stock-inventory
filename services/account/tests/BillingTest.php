<?php

declare(strict_types=1);

namespace Gnango\Account\Tests;

use Gnango\Account\Application\Vat;
use Gnango\Account\Domain\Months;
use Gnango\Account\Domain\PaymentMethod;
use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\Shop;
use Gnango\Account\Domain\SubscriptionPayment;
use Gnango\Account\Domain\SubscriptionStatus;
use Gnango\Account\Domain\SuspensionReason;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use PHPUnit\Framework\TestCase;

final class BillingTest extends TestCase
{
    private const ADMIN = '0192e3a0-0000-7000-8000-0000000000ad';

    private function now(string $when = '2026-12-05T10:00:00+00:00'): \DateTimeImmutable
    {
        return new \DateTimeImmutable($when);
    }

    private function shop(): Shop
    {
        $shop = Shop::open('Boutique Awa', 'SN', null, 'boutique-awa', $this->now());
        $shop->pullEvents();

        return $shop;
    }

    /** @param list<object> $events @return list<string> */
    private function types(array $events): array
    {
        return array_map(static fn ($e): string => $e->type(), $events);
    }

    public function testMonthsAreAddedWithoutOverflowingTheShortOnes(): void
    {
        self::assertSame('2027-02-28', Months::add(new \DateTimeImmutable('2027-01-31'), 1)->format('Y-m-d'));
        self::assertSame('2028-02-29', Months::add(new \DateTimeImmutable('2027-12-31'), 2)->format('Y-m-d'));
        self::assertSame('2027-12-05', Months::add(new \DateTimeImmutable('2026-12-05'), 12)->format('Y-m-d'));
        self::assertSame('2028-12-05', Months::add(new \DateTimeImmutable('2026-12-05'), 24)->format('Y-m-d'));
    }

    public function testTheVatIsTheShareOfTheGrossRoundedHalfToEven(): void
    {
        self::assertSame([2288, 12712], Vat::split(15000, 1800)); // 15000 * 18 / 118 = 2288.13
        self::assertSame([0, 500], Vat::split(500, 0));
        self::assertSame([1, 2], Vat::split(3, 5000), '3 * 50 / 150 = 1 exactly');
        self::assertSame([1, 3], Vat::split(4, 5000), '4 * 50 / 150 = 1.33');
        // exactly half goes to the even neighbour: 0.5 -> 0, 1.5 -> 2, 2.5 -> 2
        self::assertSame([0, 2, 2], [Vat::split(1, 10000)[0], Vat::split(3, 10000)[0], Vat::split(5, 10000)[0]]);
    }

    public function testAPaymentExtendsTheDemoIntoAPaidPeriodAndThenExtendsThePaidOne(): void
    {
        $shop = $this->shop();
        $standard = Plan::STANDARD->defaults();
        $shop->applyPayment($standard, 12, $this->now());
        self::assertSame(['standard', 'active', '2027-12-05', '2026-12-05'], [$shop->plan()->value, $shop->status()->value, $shop->endsAt()?->format('Y-m-d'), $shop->periodStart()?->format('Y-m-d')]);
        self::assertSame(2, $shop->subscriptionVersion());
        $event = $shop->pullEvents()[0];
        self::assertSame(['account.subscription.changed.v1', 2, 'active', 5], [$event->type(), $event->aggregateVersion(), $event->data()['status'], $event->data()['max_users']]);

        // paid again before it ends: the new months follow the running period, the start stays
        $shop->applyPayment($standard, 1, $this->now('2027-06-01T00:00:00+00:00'));
        self::assertSame(['2028-01-05', '2026-12-05'], [$shop->endsAt()?->format('Y-m-d'), $shop->periodStart()?->format('Y-m-d')]);
        // paid after it ended: it starts again today
        $shop->applyPayment($standard, 1, $this->now('2028-03-01T00:00:00+00:00'));
        self::assertSame(['2028-04-01', '2028-03-01'], [$shop->endsAt()?->format('Y-m-d'), $shop->periodStart()?->format('Y-m-d')]);
    }

    public function testThePlanChosenWhenPayingReplacesTheOne(): void
    {
        $shop = $this->shop();
        $shop->applyPayment(Plan::STANDARD->defaults(), 1, $this->now());
        $shop->applyPayment(Plan::BUSINESS->defaults(), 1, $this->now('2026-12-10T00:00:00+00:00'));
        self::assertSame('business', $shop->plan()->value);
        self::assertContains('analytics', $shop->featuresAt($this->now('2026-12-11T00:00:00+00:00')));
        self::assertNull($shop->spec()->maxUsers);
    }

    public function testThePaymentRulesAreChecked(): void
    {
        $shop = $this->shop();
        foreach ([[Plan::STARTER->defaults(), 1], [Plan::STANDARD->defaults(), 0], [Plan::STANDARD->defaults(), 25]] as [$spec, $months]) {
            try {
                $shop->applyPayment($spec, $months, $this->now());
                self::fail('a bad payment was applied');
            } catch (InvalidValue) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame(1, $shop->subscriptionVersion(), 'nothing changed');
    }

    public function testASuspensionForNonPaymentIsLiftedByAPaymentButAnotherOneIsNot(): void
    {
        $shop = $this->shop();
        $shop->suspend(SuspensionReason::NON_PAYMENT, '  Facture de novembre ', self::ADMIN, $this->now());
        self::assertSame(['suspended', true, 'Facture de novembre', []], [$shop->statusAt($this->now())->value, $shop->statusAt($this->now())->blocked(), $shop->suspension()?->note, $shop->featuresAt($this->now())]);
        self::assertSame(['account.shop.suspended.v1', 'account.subscription.changed.v1'], $this->types($shop->pullEvents()));

        $shop->applyPayment(Plan::STANDARD->defaults(), 1, $this->now('2026-12-06T00:00:00+00:00'));
        self::assertSame(['active', null], [$shop->status()->value, $shop->suspension()]);
        self::assertSame(['account.shop.reinstated.v1', 'account.subscription.changed.v1'], $this->types($shop->pullEvents()));

        $shop->suspend(SuspensionReason::OTHER, null, self::ADMIN, $this->now('2026-12-07T00:00:00+00:00'));
        $shop->pullEvents();
        $shop->applyPayment(Plan::STANDARD->defaults(), 1, $this->now('2026-12-08T00:00:00+00:00'));
        self::assertSame('suspended', $shop->status()->value, 'a payment does not lift a suspension for another reason');
        $shop->reinstate(self::ADMIN, $this->now('2026-12-09T00:00:00+00:00'));
        self::assertSame('active', $shop->status()->value);
    }

    public function testReinstatingAnExpiredShopDoesNotReopenIt(): void
    {
        $shop = $this->shop();
        $shop->suspend(SuspensionReason::OTHER, null, self::ADMIN, $this->now());
        $shop->reinstate(self::ADMIN, $this->now('2027-03-01T00:00:00+00:00'));
        self::assertSame(['trial', 'expired'], [$shop->status()->value, $shop->statusAt($this->now('2027-03-01T00:00:00+00:00'))->value], 'the 30 days of demo are long gone');
        $shop->reinstate(self::ADMIN, $this->now());
        self::assertSame(3, $shop->subscriptionVersion(), 'lifting nothing changes nothing');
    }

    public function testAFeatureIsSwitchedForOneShopAndPutBack(): void
    {
        $shop = $this->shop();
        $now = $this->now();
        $shop->changeSubscription(Plan::STANDARD->defaults(), SubscriptionStatus::ACTIVE, $now->modify('+1 year'), null, null, null, $now, ['analytics' => true, 'social.whatsapp' => false]);
        self::assertContains('analytics', $shop->featuresAt($now));
        self::assertNotContains('social.whatsapp', $shop->featuresAt($now));
        self::assertSame(['analytics' => true, 'social.whatsapp' => false], $shop->overrides());
        $shop->changeSubscription(Plan::STANDARD->defaults(), SubscriptionStatus::ACTIVE, $now->modify('+1 year'), null, null, null, $now, ['analytics' => null]);
        self::assertSame(['social.whatsapp' => false], $shop->overrides());
        $this->expectException(InvalidValue::class);
        $shop->changeSubscription(Plan::STANDARD->defaults(), SubscriptionStatus::ACTIVE, null, null, null, null, $now, ['teleport' => true]);
    }

    public function testASubscriptionPaymentIsPaidOnceAndAFailedOneStaysFailed(): void
    {
        $now = $this->now();
        $payment = SubscriptionPayment::online('0192e3a0-0000-7000-8000-0000000000c1', '0192e3a0-0000-7000-8000-0000000000a1', Plan::STANDARD, 3, new Money(45000, Currency::XOF), PaymentMethod::SPI, $now, self::ADMIN);
        self::assertSame([], $payment->pullEvents());
        self::assertTrue($payment->confirm($now));
        self::assertFalse($payment->confirm($now), 'a webhook can arrive twice');
        self::assertSame(['account.subscription.paid.v1'], $this->types($payment->pullEvents()));

        $failed = SubscriptionPayment::online('0192e3a0-0000-7000-8000-0000000000c2', '0192e3a0-0000-7000-8000-0000000000a1', Plan::STANDARD, 1, new Money(15000, Currency::XOF), PaymentMethod::SPI, $now, self::ADMIN);
        $failed->fail();
        $this->expectException(\Gnango\Account\Domain\PaymentFailed::class);
        $failed->confirm($now);
    }

    public function testOnlineMeansSpiOrStripeAndTheAmountIsChecked(): void
    {
        foreach ([fn () => SubscriptionPayment::online('0192e3a0-0000-7000-8000-0000000000c1', '0192e3a0-0000-7000-8000-0000000000a1', Plan::STANDARD, 1, new Money(1, Currency::XOF), PaymentMethod::CASH, $this->now(), self::ADMIN), fn () => SubscriptionPayment::received('0192e3a0-0000-7000-8000-0000000000c1', '0192e3a0-0000-7000-8000-0000000000a1', Plan::STANDARD, 1, new Money(0, Currency::XOF), PaymentMethod::CASH, null, $this->now(), self::ADMIN), fn () => SubscriptionPayment::received('0192e3a0-0000-7000-8000-0000000000c1', '0192e3a0-0000-7000-8000-0000000000a1', Plan::STARTER, 1, new Money(5, Currency::XOF), PaymentMethod::CASH, null, $this->now(), self::ADMIN)] as $bad) {
            try {
                $bad();
                self::fail('a bad payment was created');
            } catch (InvalidValue) {
                self::addToAssertionCount(1);
            }
        }
        self::assertTrue(PaymentMethod::STRIPE->online());
        self::assertFalse(PaymentMethod::MOBILE_MONEY->online());
    }
}
