<?php

declare(strict_types=1);

namespace Gnango\Sales\Tests;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\ConsentRefused;
use Gnango\Sales\Domain\ConsentSource;
use Gnango\Sales\Domain\Customer;
use Gnango\Sales\Domain\Phone;
use Gnango\Sales\Domain\WhatsAppConsent;
use PHPUnit\Framework\TestCase;

final class CustomerTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';

    private function customer(): Customer
    {
        return Customer::create(self::SHOP, '+221770000000', 'Awa Diop', new \DateTimeImmutable('2026-12-05T10:00:00+00:00'), 'Awa@Example.com', ['instagram' => '@awa.d']);
    }

    public function testPhonesAreInternationalAndCleaned(): void
    {
        self::assertSame('+221770000000', Phone::e164('00221 77 000 00 00'));
        self::assertSame('+33612345678', Phone::e164('+33 (6) 12-34-56-78'));
        foreach (['770000000', 'abc', '+0123456789', '+12'] as $bad) {
            try {
                Phone::e164($bad);
                self::fail("{$bad} should be refused");
            } catch (InvalidValue) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testACustomerIsCreatedCleanedAndAnnounced(): void
    {
        $c = $this->customer();
        self::assertSame(['instagram' => 'awa.d'], $c->socials);
        self::assertSame('awa@example.com', $c->email);
        self::assertSame(1, $c->version);
        self::assertSame('sales.customer.changed.v1', $c->pullEvents()[0]->type());
        $this->expectException(InvalidValue::class);
        Customer::create(self::SHOP, '+221770000000', ' ', new \DateTimeImmutable());
    }

    public function testAnOrderTeachesTheCustomerWithoutOverwritingWhatIsKnown(): void
    {
        $c = $this->customer();
        $c->pullEvents();
        self::assertTrue($c->learn('Other name', Channel::TIKTOK, '@awa_tt'));
        self::assertSame('Awa Diop', $c->name);
        self::assertSame(['instagram' => 'awa.d', 'tiktok' => 'awa_tt'], $c->socials);
        self::assertFalse($c->learn('', Channel::STORE, null));
        self::assertFalse($c->learnEmail('new@x.io', false), 'an email already known is kept');
        self::assertFalse(Customer::create(self::SHOP, '+221771111111', 'B', new \DateTimeImmutable())->learnEmail('a@b.io', true), 'an email held by someone else is not taken');
    }

    public function testTheWhatsAppConsentCannotBeForcedBackByTheShopAfterARefusal(): void
    {
        $c = $this->customer();
        $at = new \DateTimeImmutable('2026-12-06T10:00:00+00:00');
        self::assertFalse($c->canReceiveWhatsAppMarketing());
        self::assertTrue($c->agreeWhatsApp(ConsentSource::SHOP, $at));
        self::assertFalse($c->agreeWhatsApp(ConsentSource::SHOP, $at), 'already granted');
        self::assertTrue($c->refuseWhatsApp($at, stop: true));
        self::assertSame(WhatsAppConsent::WITHDRAWN, $c->consent);
        try {
            $c->agreeWhatsApp(ConsentSource::SHOP, $at);
            self::fail('the shop cannot re-grant');
        } catch (ConsentRefused) {
            self::addToAssertionCount(1);
        }
        self::assertTrue($c->agreeWhatsApp(ConsentSource::REPLY, $at), 'the customer can come back themselves');
    }

    public function testPurchasesAddUp(): void
    {
        $c = $this->customer();
        $c->recordPurchase(Money::of(15000, 'XOF'), new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $c->recordPurchase(Money::of(500, 'XOF'), new \DateTimeImmutable('2026-12-09T10:00:00+00:00'));
        self::assertSame([2, 15500], [$c->ordersCount, $c->totalSpent?->amount]);
        self::assertSame('2026-12-05', $c->firstPurchaseAt?->format('Y-m-d'));
        self::assertSame('2026-12-09', $c->lastPurchaseAt?->format('Y-m-d'));
    }
}
