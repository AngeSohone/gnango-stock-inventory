<?php

declare(strict_types=1);

namespace Gnango\Account\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Account\Application\Authorize;
use Gnango\Account\Application\ChangeMember;
use Gnango\Account\Application\CreateShop;
use Gnango\Account\Application\GetShop;
use Gnango\Account\Application\Invitations;
use Gnango\Account\Application\InviteMember;
use Gnango\Account\Application\MyShops;
use Gnango\Account\Application\UpdateShop;
use Gnango\Account\Domain\ProfilePatch;
use Gnango\Account\Infrastructure\DbalInvitationRepository;
use Gnango\Account\Infrastructure\DbalShopRepository;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\PermissionDenied;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Persistence\OutboxEventBus;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Identity;
use Gnango\Kernel\Security\Role;
use Gnango\Kernel\Tests\TestDatabases;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class AccountPostgresTest extends TestCase
{
    private const ADMIN = '0192e3a0-0000-7000-8000-0000000000ad';

    private static string $url = '';
    private Connection $connection;
    private DbalUnitOfWork $uow;
    private DbalShopRepository $shops;
    private FixedClock $clock;

    public static function setUpBeforeClass(): void
    {
        if (TestDatabases::url() === null) {
            self::markTestSkipped('TEST_DATABASE_URL is not set');
        }
        self::$url = TestDatabases::create('account_test', dirname(__DIR__, 2).'/migrations');
    }

    public static function tearDownAfterClass(): void
    {
        TestDatabases::dropAll();
    }

    protected function setUp(): void
    {
        $this->connection = ConnectionFactory::create(self::$url);
        $this->connection->executeStatement('TRUNCATE shops, shop_members, invitations, outbox');
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $this->uow = new DbalUnitOfWork($this->connection);
        $this->shops = new DbalShopRepository($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    private function admin(): Actor
    {
        return new Actor(self::ADMIN, null, Role::ADMIN);
    }

    private function adminIdentity(): Identity
    {
        return new Identity(self::ADMIN, null, null, false, true);
    }

    private function open(string $name = 'Boutique Awa', string $currency = 'XOF'): string
    {
        $create = new CreateShop($this->shops, new OutboxEventBus($this->connection, $this->clock, 'account'), $this->clock, $this->uow);

        return $create($this->adminIdentity(), $name, $currency === 'XOF' ? 'SN' : 'FR', $currency)->id;
    }

    public function testAnAdministratorOpensAShopAndItsEventIsInTheOutbox(): void
    {
        $id = $this->open();

        $shop = (new GetShop($this->shops, $this->uow))($this->admin(), $id);
        self::assertSame(['Boutique Awa', 'XOF'], [$shop->name(), $shop->currency()->value]);

        $row = $this->connection->fetchAssociative("SELECT routing_key, envelope, published_at FROM outbox WHERE routing_key = 'account.shop.created.v1'");
        self::assertIsArray($row);
        self::assertSame('account.shop.created.v1', $row['routing_key']);
        self::assertNull($row['published_at']);
        $envelope = json_decode((string) $row['envelope'], true);
        self::assertSame([$id, $id, 'account'], [$envelope['subject'], $envelope['shopid'], $envelope['source']]);
        self::assertSame('XOF', $envelope['data']['currency']);
    }

    public function testAnOwnerReadsOnlyTheirOwnShop(): void
    {
        $a = $this->open('Boutique A');
        $b = $this->open('Boutique B', 'EUR');
        $get = new GetShop($this->shops, $this->uow);

        self::assertSame('Boutique A', $get(new Actor('0192e3a0-0000-7000-8000-000000000001', $a, Role::OWNER), $a)->name());
        $this->expectException(NotFound::class);
        $get(new Actor('0192e3a0-0000-7000-8000-000000000001', $a, Role::OWNER), $b);
    }

    public function testRowLevelSecurityHidesShopsEvenWithoutAnyApplicationCheck(): void
    {
        $a = $this->open('Boutique A');
        $b = $this->open('Boutique B');

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM shops'), 'no scope: nothing visible');
        $seen = $this->uow->transactional($a, fn (): array => $this->connection->fetchFirstColumn('SELECT id FROM shops'));
        self::assertSame([$a], $seen);
        self::assertNotSame($a, $b);
    }

    public function testAShopScopeCannotOpenAnotherShop(): void
    {
        $this->expectException(\Throwable::class);
        $this->uow->transactional('0192e3a0-0000-7000-8000-0000000000a1', fn () => $this->connection->executeStatement(
            "INSERT INTO shops (id, name, currency, country, slug, created_at) VALUES ('0192e3a0-0000-7000-8000-0000000000a2', 'x', 'XOF', 'SN', 'xxx', now())",
        ));
    }

    public function testOnlyAdministratorsOpenShops(): void
    {
        $create = new CreateShop($this->shops, new OutboxEventBus($this->connection, $this->clock, 'account'), $this->clock, $this->uow);
        $this->expectException(PermissionDenied::class);
        $create(new Identity('0192e3a0-0000-7000-8000-000000000001', 'owner@example.com', null, true, false), 'Boutique', 'SN');
    }

    private function change(string $id, string $plan = 'business', string $status = 'active', ?string $stripe = 'acct_1'): \Gnango\Account\Domain\Shop
    {
        $change = new \Gnango\Account\Application\ChangeSubscription($this->shops, new OutboxEventBus($this->connection, $this->clock, 'account'), $this->uow);

        return $change($this->admin(), $id, \Gnango\Account\Domain\Plan::parse($plan), \Gnango\Account\Domain\SubscriptionStatus::parse($status), new \DateTimeImmutable('2027-01-05T10:00:00+00:00'), $stripe, 'spi-1', null);
    }

    public function testANewShopStartsItsTrialAndTellsItsSubscriptionWithAVersion(): void
    {
        $id = $this->open();
        $shop = (new GetShop($this->shops, $this->uow))($this->admin(), $id);
        self::assertSame(['starter', 'trial', 1, '2027-01-04'], [$shop->plan()->value, $shop->status()->value, $shop->subscriptionVersion(), $shop->endsAt()?->format('Y-m-d')]);
        $row = $this->connection->fetchAssociative("SELECT envelope FROM outbox WHERE routing_key = 'account.subscription.changed.v1'");
        self::assertIsArray($row);
        $envelope = json_decode((string) $row['envelope'], true);
        self::assertSame([1, 'starter', 200, 2], [$envelope['aggregateversion'], $envelope['data']['plan'], $envelope['data']['max_products'], $envelope['data']['max_users']]);
        self::assertNotContains('analytics', $envelope['data']['features']);
    }

    public function testAnAdministratorChangesTheSubscriptionAndEveryChangeIsAVersionedEvent(): void
    {
        $id = $this->open();
        $this->change($id);
        $this->change($id, 'business', 'suspended');
        $shop = (new GetShop($this->shops, $this->uow))($this->admin(), $id);
        self::assertSame(['business', 'suspended', 3, 'acct_1', 'spi-1', null], [$shop->plan()->value, $shop->status()->value, $shop->subscriptionVersion(), $shop->stripeAccountId(), $shop->spiMerchantId(), $shop->paypalMerchantId()]);
        $versions = $this->connection->fetchFirstColumn("SELECT envelope->>'aggregateversion' FROM outbox WHERE routing_key = 'account.subscription.changed.v1' ORDER BY (envelope->>'aggregateversion')::int");
        self::assertSame(['1', '2', '3'], $versions);

        $owner = new Actor('0192e3a0-0000-7000-8000-000000000001', $id, Role::OWNER);
        $this->expectException(PermissionDenied::class);
        (new \Gnango\Account\Application\ChangeSubscription($this->shops, new OutboxEventBus($this->connection, $this->clock, 'account'), $this->uow))($owner, $id, \Gnango\Account\Domain\Plan::BUSINESS, \Gnango\Account\Domain\SubscriptionStatus::ACTIVE, null, null, null, null);
    }

    private const OWNER = '0192e3a0-0000-7000-8000-0000000000a1';
    private const VENDOR = '0192e3a0-0000-7000-8000-0000000000a2';

    private function bus(): OutboxEventBus
    {
        return new OutboxEventBus($this->connection, $this->clock, 'account');
    }

    /** A self-service shop: its owner is its first member. */
    private function selfService(string $name = 'Boutique Awa', string $owner = self::OWNER, string $email = 'awa@example.com'): \Gnango\Account\Domain\Shop
    {
        $create = new CreateShop($this->shops, $this->bus(), $this->clock, $this->uow, selfService: true);

        return $create(new Identity($owner, $email, null, true, false), $name, 'SN');
    }

    public function testASelfServiceShopKeepsItsProfileAndItsOwnerAndFindsThemAgain(): void
    {
        $shop = $this->selfService();
        self::assertSame('boutique-awa', $shop->slug());

        $found = $this->uow->transactional($shop->id, fn () => $this->shops->get($shop->id));
        self::assertNotNull($found);
        self::assertSame(['Boutique Awa', 'SN', 1800, ['fr', 'en'], 7, 1], [$found->name(), $found->country, $found->taxBp(), $found->languages(), $found->returnWindowDays(), $found->version()]);
        self::assertSame([[self::OWNER, 'awa@example.com', 'owner', true]], array_map(static fn ($m): array => [$m->userId, $m->email, $m->role->value, $m->active], $found->members()));

        $mine = (new MyShops($this->shops, $this->uow))(self::OWNER);
        self::assertSame([[$shop->id, 'owner']], array_map(static fn (array $m): array => [$m['shop']->id, $m['role']->value], $mine));
        self::assertSame([], (new MyShops($this->shops, $this->uow))(self::VENDOR));
    }

    public function testTheAddressIsUniqueAcrossShopsEvenWhenTheyCannotSeeEachOther(): void
    {
        $first = $this->selfService('Awa Wax');
        $second = $this->selfService('Awa Wax', self::VENDOR, 'moussa@example.com');
        self::assertSame(['awa-wax', 'awa-wax-2'], [$first->slug(), $second->slug()]);

        $update = new UpdateShop($this->shops, $this->bus(), $this->uow);
        $owner = new Actor(self::VENDOR, $second->id, Role::OWNER);
        try {
            $update($owner, 1, new ProfilePatch(slug: 'awa-wax'));
            self::fail('the address of another shop was taken');
        } catch (AlreadyExists $e) {
            self::assertSame('SLUG_TAKEN', $e->code());
        }
        self::assertSame('awa-wax-4', $update($owner, 1, new ProfilePatch(slug: 'awa-wax-4'))->slug());
        // the database settles the race the check cannot see
        $this->expectException(AlreadyExists::class);
        $this->uow->system(fn () => $this->shops->update(\Gnango\Account\Domain\Shop::restore($second->id, $second->createdAt, 'SN', 'Awa Wax', 'awa-wax', 'XOF', 1800, ['fr'], 7, 0, null, null, null, null, [], [], [], 9)));
    }

    public function testTheProfileIsEditedUnderIfMatchAndAnnouncedThroughTheOutbox(): void
    {
        $shop = $this->selfService();
        $update = new UpdateShop($this->shops, $this->bus(), $this->uow);
        $owner = new Actor(self::OWNER, $shop->id, Role::OWNER);

        $updated = $update($owner, 1, new ProfilePatch(taxBp: 1850, deliveryFee: 1500, freeDeliveryFrom: 50000, paypal: 'pay@example.com', bank: ['holder' => 'Awa Diop', 'account' => 'DE89 3704 0044 0532 0130 00'], siret: '73282932000074'));
        self::assertSame(2, $updated->version());
        $found = $this->uow->transactional($shop->id, fn () => $this->shops->get($shop->id));
        self::assertSame([1850, 1500, 50000, '73282932000074', 'pay@example.com', 'DE89370400440532013000'], [$found?->taxBp(), $found?->deliveryFee(), $found?->freeDeliveryFrom(), $found?->siret(), $found?->manualPayments()['paypal'], $found?->manualPayments()['bank']['account']]);

        $envelope = json_decode((string) $this->connection->fetchOne("SELECT envelope FROM outbox WHERE routing_key = 'account.shop.updated.v1'"), true);
        self::assertSame([2, '18.50', 1500, 'pay@example.com'], [$envelope['aggregateversion'], $envelope['data']['tax_rate'], $envelope['data']['delivery_fee'], $envelope['data']['manual_payments']['paypal']]);

        try {
            $update($owner, 1, new ProfilePatch(deliveryFee: 0));
            self::fail('a stale version was accepted');
        } catch (VersionConflict) {
            self::assertSame(1500, $this->uow->transactional($shop->id, fn () => $this->shops->get($shop->id))?->deliveryFee(), 'nothing was written');
        }
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM outbox WHERE routing_key = 'account.shop.updated.v1'"), 'and nothing was announced');
    }

    public function testAnInvitationBringsAVendorInAndTheTeamIsRowLevelIsolated(): void
    {
        $shop = $this->selfService();
        $other = $this->selfService('Boutique B', '0192e3a0-0000-7000-8000-0000000000b1', 'b@example.com');
        $owner = new Actor(self::OWNER, $shop->id, Role::OWNER);
        $invitations = new DbalInvitationRepository($this->connection);
        $invite = new InviteMember($this->shops, $invitations, $this->bus(), $this->clock, $this->uow);

        $invitation = $invite($owner, 'Moussa@Example.com', Role::VENDOR);
        $event = json_decode((string) $this->connection->fetchOne("SELECT envelope FROM outbox WHERE routing_key = 'account.member.invited.v1'"), true);
        self::assertSame([$invitation->token, 'moussa@example.com', 'Boutique Awa'], [$event['data']['accept_token'], $event['data']['email'], $event['data']['shop_name']]);

        $flow = new Invitations($this->shops, $invitations, $this->bus(), $this->clock, $this->uow);
        self::assertCount(1, $flow->pending($owner));
        self::assertSame([], $flow->pending(new Actor('0192e3a0-0000-7000-8000-0000000000b1', $other->id, Role::OWNER)), 'another shop does not see it');

        [$joined, $role] = $flow->accept(new Identity(self::VENDOR, 'moussa@example.com', null, true, false), $invitation->token);
        self::assertSame([$shop->id, Role::VENDOR], [$joined->id, $role]);
        self::assertSame([], $flow->pending($owner));
        self::assertSame(Role::VENDOR, $this->uow->transactional($shop->id, fn () => $this->shops->get($shop->id))?->roleOf(self::VENDOR));
        self::assertSame([[$shop->id, 'vendor']], array_map(static fn (array $m): array => [$m['shop']->id, $m['role']->value], (new MyShops($this->shops, $this->uow))(self::VENDOR)));

        try {
            $flow->accept(new Identity(self::VENDOR, 'moussa@example.com', null, true, false), $invitation->token);
            self::fail('a link was used twice');
        } catch (NotFound) {
            self::addToAssertionCount(1);
        }

        // row-level security: the members of a shop are invisible to another shop's scope, and without any scope
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM shop_members'));
        self::assertSame(2, (int) $this->uow->transactional($shop->id, fn () => $this->connection->fetchOne('SELECT count(*) FROM shop_members')));
        self::assertSame(0, (int) $this->uow->transactional($other->id, fn () => $this->connection->fetchOne('SELECT count(*) FROM shop_members WHERE user_id = ?', [self::VENDOR])));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM invitations'));
    }

    public function testTheTeamKeepsAnOwnerAndTheGatewayGetsADecision(): void
    {
        $shop = $this->selfService();
        $owner = new Actor(self::OWNER, $shop->id, Role::OWNER);
        $flow = new Invitations($this->shops, new DbalInvitationRepository($this->connection), $this->bus(), $this->clock, $this->uow);
        $invitation = (new InviteMember($this->shops, new DbalInvitationRepository($this->connection), $this->bus(), $this->clock, $this->uow))($owner, 'moussa@example.com', Role::VENDOR);
        $flow->accept(new Identity(self::VENDOR, 'moussa@example.com', null, true, false), $invitation->token);

        $change = new ChangeMember($this->shops, $this->bus(), $this->uow);
        $change($owner, self::VENDOR, null, false);
        $authorize = new Authorize($this->shops, $this->clock, $this->uow);
        self::assertSame('owner', $authorize(self::OWNER, $shop->id)['role']);
        try {
            $authorize(self::VENDOR, $shop->id);
            self::fail('a deactivated member was authorised');
        } catch (PermissionDenied) {
            self::addToAssertionCount(1);
        }
        try {
            $change($owner, self::OWNER, Role::VENDOR, null);
            self::fail('the shop lost its owner');
        } catch (\Gnango\Account\Domain\ShopMustHaveAnOwner) {
            self::assertSame('owner', $authorize(self::OWNER, $shop->id)['role'], 'nothing was written');
        }
        // a shop is only decided about in its own scope
        $this->expectException(PermissionDenied::class);
        $authorize(self::OWNER, '0192e3a0-0000-7000-8000-0000000000f0');
    }
}
