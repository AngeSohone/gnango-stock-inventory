<?php

declare(strict_types=1);

namespace Gnango\Account\Tests;

use Gnango\Account\Domain\Invitation;
use Gnango\Account\Domain\InvitationInvalid;
use Gnango\Account\Domain\Market;
use Gnango\Account\Domain\Markets;
use Gnango\Account\Domain\PaymentDetails;
use Gnango\Account\Domain\ProductTypes;
use Gnango\Account\Domain\ProfilePatch;
use Gnango\Account\Domain\Rates;
use Gnango\Account\Domain\Shop;
use Gnango\Account\Domain\ShopMustHaveAnOwner;
use Gnango\Account\Domain\Slug;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Error\PermissionDenied;
use Gnango\Kernel\Security\Role;
use PHPUnit\Framework\TestCase;

final class ShopTest extends TestCase
{
    private const OWNER = '0192e3a0-0000-7000-8000-0000000000a1';
    private const VENDOR = '0192e3a0-0000-7000-8000-0000000000a2';

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-05T10:00:00+00:00');
    }

    private function shop(?string $owner = self::OWNER): Shop
    {
        $shop = Shop::open('  Boutique   Awa ', 'sn', null, 'boutique-awa', $this->now(), ['shoes', 'clothing'], $owner, 'Awa@Example.com');
        $shop->pullEvents();

        return $shop;
    }

    /** @param list<object> $events @return list<string> */
    private function types(array $events): array
    {
        return array_map(static fn ($e): string => $e->type(), $events);
    }

    public function testOpeningAShopStartsItsDemoAndRecordsTheEvents(): void
    {
        $shop = Shop::open('  Boutique   Awa ', 'sn', null, 'boutique-awa', $this->now(), ['shoes', 'clothing', 'shoes'], self::OWNER, 'Awa@Example.com');
        self::assertSame(['Boutique Awa', 'SN', 'XOF', 1800, ['fr', 'en'], ['clothing', 'shoes']], [$shop->name(), $shop->country, $shop->currency()->value, $shop->taxBp(), $shop->languages(), $shop->productTypes()]);
        self::assertSame(Market::UEMOA, $shop->market());
        self::assertSame('awa@example.com', $shop->members()[0]->email);
        $events = $shop->pullEvents();
        self::assertSame(['account.shop.created.v1', 'account.member.added.v1', 'account.subscription.changed.v1'], $this->types($events));
        self::assertSame([], $shop->pullEvents(), 'events are pulled once');
        self::assertSame(['18.00', 'SN', self::OWNER], [$events[0]->data()['tax_rate'], $events[0]->data()['country'], $events[0]->data()['owner_user_id']]);
    }

    public function testAnAdministratorOpensAShopWithoutAnOwner(): void
    {
        $shop = $this->shop(null);
        self::assertSame([], $shop->members());
    }

    public function testTheCountryDecidesTheMarketTheCurrencyAndTheVat(): void
    {
        self::assertSame([Market::EUROPE, 'EUR', 2000], [Markets::marketOf('fr'), Shop::open('Awa', 'FR', null, 'awa-shop', $this->now())->currency()->value, Markets::defaultTaxBp('FR')]);
        self::assertSame('USD', Shop::open('Awa', 'US', null, 'awa-shop', $this->now())->currency()->value);
        self::assertSame(['XOF'], Markets::profile('CI')['currencies']);
        self::assertSame(['stripe', 'spi'], [Markets::profile('FR')['payout_provider'], Markets::profile('SN')['payout_provider']]);
        self::assertSame('19.25', Markets::profile('CM')['tax_rate']);
        self::assertSame('0.00', Markets::profile('US')['tax_rate'], 'no single national rate');
        self::assertContains('SN', Markets::supported());
    }

    public function testRefusesABadNameCountryOrCurrency(): void
    {
        foreach ([['A', 'SN', null], ['Awa', 'SENEGAL', null], ['Awa', 'SN', 'EUR'], ['Awa', 'SN', 'ABC']] as [$name, $country, $currency]) {
            try {
                Shop::open($name, $country, $currency, 'awa-shop', $this->now());
                self::fail("{$name} {$country} {$currency} was accepted");
            } catch (InvalidValue) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testSlugs(): void
    {
        self::assertSame('boutique-d-awa', Slug::slugify("Boutique d'Awa !"));
        self::assertSame('cafe-creme', Slug::slugify('Café Crème'));
        self::assertSame('x-boutique', Slug::slugify('X'));
        self::assertSame('awa', Slug::check('  AWA '));
        foreach (['ab', 'www', '-awa', 'awa-', 'aw--a', 'awa_shop', str_repeat('a', 41)] as $bad) {
            try {
                Slug::check($bad);
                self::fail("{$bad} was accepted");
            } catch (InvalidValue) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('awa-wax-3', Slug::firstFree('Awa Wax', static fn (string $s): bool => in_array($s, ['awa-wax', 'awa-wax-2'], true)));
        self::assertSame('shop-2', Slug::firstFree('Shop', static fn (): bool => false), 'a reserved word is skipped');
    }

    public function testTheProfileIsEditedAndAnnouncedWithAVersion(): void
    {
        $shop = $this->shop();
        $shop->updateProfile(new ProfilePatch(taxBp: 1850, deliveryFee: 1500, freeDeliveryFrom: 50000, expressFee: 3000, returnWindowDays: 14, languages: ['en', 'en'], paypal: 'Pay@Example.com', bank: ['holder' => ' Awa  Diop ', 'account' => 'FR14 2004 1010 0505 0001 3M02 606', 'bic' => 'ntsbdeb1'], siret: '732 829 320 00074', logo: 'https://cdn.example.com/logo.png'));
        self::assertSame(2, $shop->version());
        $event = $shop->pullEvents()[0];
        self::assertSame('account.shop.updated.v1', $event->type());
        $data = $event->data();
        self::assertSame(['18.50', 1500, 50000, 3000, 14, ['en']], [$data['tax_rate'], $data['delivery_fee'], $data['free_delivery_from'], $data['express_fee'], $data['return_window_days'], $data['languages']]);
        self::assertSame('pay@example.com', $data['manual_payments']['paypal']);
        self::assertSame(['holder' => 'Awa Diop', 'account' => 'FR1420041010050500013M02606', 'bic' => 'NTSBDEB1'], $data['manual_payments']['bank']);
        self::assertSame(2, $event->aggregateVersion());

        $shop->updateProfile(new ProfilePatch(clearFreeDelivery: true, clearExpress: true, clearPaypal: true, clearBank: true, clearLogo: true, siret: ''));
        self::assertSame([null, null, null, [], null], [$shop->freeDeliveryFrom(), $shop->expressFee(), $shop->siret(), $shop->manualPayments(), $shop->logo()]);
    }

    public function testTheProfileRefusesWhatIsOutOfRange(): void
    {
        $shop = $this->shop();
        foreach ([
            new ProfilePatch(languages: ['de']), new ProfilePatch(languages: []), new ProfilePatch(returnWindowDays: 91), new ProfilePatch(deliveryFee: -1),
            new ProfilePatch(deliveryFee: 100_000_001), new ProfilePatch(freeDeliveryFrom: 0), new ProfilePatch(expressFee: 0), new ProfilePatch(currency: 'EUR'),
            new ProfilePatch(logo: 'ftp://x/y.png'), new ProfilePatch(slug: 'admin'), new ProfilePatch(name: 'A'),
        ] as $patch) {
            try {
                $shop->updateProfile($patch);
                self::fail('a bad patch was accepted');
            } catch (InvalidValue) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testPaymentDetailsAreChecked(): void
    {
        self::assertSame('https://paypal.me/awa', PaymentDetails::paypal('https://paypal.me/awa'));
        self::assertSame('FR1420041010050500013M02606', PaymentDetails::bank('Awa', 'fr14-2004 1010 0505 0001 3m02 606')['account']);
        self::assertSame('DE89370400440532013000', PaymentDetails::bank('Awa', 'DE89 3704 0044 0532 0130 00')['account']);
        self::assertSame('12345678', PaymentDetails::bank('Awa', '12345678')['account'], 'a local account number is not an IBAN');
        self::assertSame('73282932000074', PaymentDetails::siret('732 829 320 00074'));
        self::assertSame('35600000000001', PaymentDetails::siret('356 000 000 00001'), "La Poste's own rule: the digits add up to a multiple of 5");
        foreach ([fn () => PaymentDetails::paypal('http://paypal.me/awa'), fn () => PaymentDetails::paypal('https://evil.example/paypal.me'), fn () => PaymentDetails::bank('Awa', 'FR14 2004 1010 0505 0001 3M02 607'), fn () => PaymentDetails::bank('A', '12345678'), fn () => PaymentDetails::bank('Awa', 'ABC'), fn () => PaymentDetails::bank('Awa', '12345678', 'XY'), fn () => PaymentDetails::siret('73282932000075'), fn () => PaymentDetails::siret('123')] as $bad) {
            try {
                $bad();
                self::fail('a bad payment detail was accepted');
            } catch (InvalidValue) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testProductTypesAndRates(): void
    {
        self::assertSame(['clothing', 'food'], ProductTypes::clean([' Food', 'clothing', 'food', '']));
        $this->expectException(InvalidValue::class);
        try {
            self::assertSame(1850, Rates::parse('18.5'));
            self::assertSame('0.05', Rates::format(5));
            ProductTypes::clean(['cars']);
        } finally {
            self::assertSame(2000, Rates::parse(20));
        }
    }

    public function testTheTeamKeepsAnOwnerAndRefusesDuplicates(): void
    {
        $shop = $this->shop();
        $shop->addMember(self::VENDOR, 'Moussa@Example.com', Role::VENDOR);
        self::assertSame(Role::VENDOR, $shop->roleOf(self::VENDOR));
        self::assertSame(2, $shop->activeMembers());
        self::assertSame(['account.member.added.v1'], $this->types($shop->pullEvents()));

        $shop->changeMember(self::VENDOR, null, false);
        self::assertNull($shop->roleOf(self::VENDOR), 'an inactive member has no role');
        $shop->addMember(self::VENDOR, 'moussa@example.com', Role::VENDOR); // joins again
        self::assertSame(Role::VENDOR, $shop->roleOf(self::VENDOR));

        try {
            $shop->addMember(self::VENDOR, 'moussa@example.com', Role::VENDOR);
            self::fail('a member was added twice');
        } catch (AlreadyExists) {
            self::addToAssertionCount(1);
        }
        $this->expectException(ShopMustHaveAnOwner::class);
        $shop->changeMember(self::OWNER, Role::VENDOR, null);
    }

    public function testAnInvitationIsAcceptedOnceByTheVerifiedAddressBeforeItExpires(): void
    {
        $shop = $this->shop();
        $invitation = Invitation::create($shop, ' Moussa@Example.com ', Role::VENDOR, self::OWNER, $this->now(), 7);
        self::assertSame(['account.member.invited.v1'], $this->types($invitation->pullEvents()));
        self::assertSame('2026-12-12T10:00:00+00:00', $invitation->expiresAt->format(\DATE_ATOM));
        self::assertGreaterThanOrEqual(43, strlen($invitation->token));

        foreach ([[false, 'moussa@example.com'], [true, 'someone@else.com']] as [$verified, $email]) {
            try {
                $invitation->accept(self::VENDOR, $email, $verified, $this->now());
                self::fail('accepted by the wrong person');
            } catch (PermissionDenied) {
                self::addToAssertionCount(1);
            }
        }
        try {
            $invitation->accept(self::VENDOR, 'moussa@example.com', true, $this->now()->modify('+8 days'));
            self::fail('accepted after it expired');
        } catch (InvitationInvalid) {
            self::addToAssertionCount(1);
        }
        $invitation->accept(self::VENDOR, 'MOUSSA@example.com', true, $this->now()->modify('+1 day'));
        self::assertSame('accepted', $invitation->status()->value);
        $this->expectException(InvitationInvalid::class);
        $invitation->accept(self::VENDOR, 'moussa@example.com', true, $this->now());
    }

    public function testCannotInviteAMemberOrAnAdminRole(): void
    {
        $shop = $this->shop();
        $this->expectException(AlreadyExists::class);
        Invitation::create($shop, 'awa@example.com', Role::VENDOR, self::OWNER, $this->now(), 7);
    }

    public function testTheDemoEndsAndTheStateIsEffectiveWithoutAnyoneNoticing(): void
    {
        $shop = $this->shop();
        self::assertSame('trial', $shop->statusAt($this->now()->modify('+29 days'))->value);
        self::assertSame(['expired', []], [$shop->statusAt($this->now()->modify('+30 days'))->value, $shop->featuresAt($this->now()->modify('+31 days'))]);
        self::assertNotSame([], $shop->featuresAt($this->now()));
    }
}
