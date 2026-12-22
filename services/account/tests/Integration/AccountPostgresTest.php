<?php

declare(strict_types=1);

namespace Gnango\Account\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Account\Application\CreateShop;
use Gnango\Account\Application\GetShop;
use Gnango\Account\Infrastructure\DbalShopRepository;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\PermissionDenied;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Persistence\OutboxEventBus;
use Gnango\Kernel\Security\Actor;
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
        $this->connection->executeStatement('TRUNCATE shops, outbox');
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

    private function open(string $name = 'Boutique Awa', string $currency = 'XOF'): string
    {
        $create = new CreateShop($this->shops, new OutboxEventBus($this->connection, $this->clock, 'account'), $this->clock, $this->uow);

        return $create($this->admin(), $name, $currency)->id;
    }

    public function testAnAdministratorOpensAShopAndItsEventIsInTheOutbox(): void
    {
        $id = $this->open();

        $shop = (new GetShop($this->shops, $this->uow))($this->admin(), $id);
        self::assertSame(['Boutique Awa', 'XOF'], [$shop->name, $shop->currency->value]);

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

        self::assertSame('Boutique A', $get(new Actor('0192e3a0-0000-7000-8000-000000000001', $a, Role::OWNER), $a)->name);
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
            "INSERT INTO shops (id, name, currency, created_at) VALUES ('0192e3a0-0000-7000-8000-0000000000a2', 'x', 'XOF', now())",
        ));
    }

    public function testOnlyAdministratorsOpenShops(): void
    {
        $create = new CreateShop($this->shops, new OutboxEventBus($this->connection, $this->clock, 'account'), $this->clock, $this->uow);
        $this->expectException(PermissionDenied::class);
        $create(new Actor('0192e3a0-0000-7000-8000-000000000001', '0192e3a0-0000-7000-8000-0000000000a1', Role::OWNER), 'Boutique', 'XOF');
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
}
