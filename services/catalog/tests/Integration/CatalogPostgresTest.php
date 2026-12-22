<?php

declare(strict_types=1);

namespace Gnango\Catalog\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Catalog\Application\CreateProduct;
use Gnango\Catalog\Application\GetProduct;
use Gnango\Catalog\Application\ListProducts;
use Gnango\Catalog\Infrastructure\DbalProductRepository;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Persistence\Migrator;
use Gnango\Kernel\Persistence\OutboxEventBus;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Against a real PostgreSQL (TEST_DATABASE_URL, a non-superuser role that may create databases): migrations,
 * the repository, the outbox and row-level security. Skipped when the variable is not set.
 */
#[Group('integration')]
final class CatalogPostgresTest extends TestCase
{
    private const SHOP_A = '0192e3a0-0000-7000-8000-0000000000a1';
    private const SHOP_B = '0192e3a0-0000-7000-8000-0000000000a2';

    private static ?Connection $admin = null;
    private static string $database = '';
    private Connection $connection;
    private DbalUnitOfWork $uow;
    private DbalProductRepository $products;
    private OutboxEventBus $events;
    private FixedClock $clock;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('TEST_DATABASE_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('TEST_DATABASE_URL is not set');
        }
        self::$admin = ConnectionFactory::create($url);
        self::$database = 'catalog_test_'.bin2hex(random_bytes(4));
        self::$admin->executeStatement('CREATE DATABASE '.self::$database);
        $parts = parse_url($url);
        $own = ConnectionFactory::create(sprintf(
            'postgresql://%s:%s@%s:%d/%s',
            rawurlencode((string) ($parts['user'] ?? '')),
            rawurlencode((string) ($parts['pass'] ?? '')),
            $parts['host'] ?? 'localhost',
            $parts['port'] ?? 5432,
            self::$database,
        ));
        (new Migrator($own))->migrate(dirname(__DIR__, 2).'/migrations');
        $own->close();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$admin !== null && self::$database !== '') {
            self::$admin->executeStatement('DROP DATABASE IF EXISTS '.self::$database.' WITH (FORCE)');
            self::$admin->close();
        }
    }

    protected function setUp(): void
    {
        $url = (string) getenv('TEST_DATABASE_URL');
        $parts = parse_url($url);
        $this->connection = ConnectionFactory::create(sprintf(
            'postgresql://%s:%s@%s:%d/%s',
            rawurlencode((string) ($parts['user'] ?? '')),
            rawurlencode((string) ($parts['pass'] ?? '')),
            $parts['host'] ?? 'localhost',
            $parts['port'] ?? 5432,
            self::$database,
        ));
        $this->connection->executeStatement('TRUNCATE products, variants, outbox CASCADE');
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $this->uow = new DbalUnitOfWork($this->connection);
        $this->products = new DbalProductRepository($this->connection);
        $this->events = new OutboxEventBus($this->connection, $this->clock, 'catalog');
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    private function create(string $shop, string $sku = 'WAX-1'): string
    {
        $owner = new Actor('0192e3a0-0000-7000-8000-000000000001', $shop, Role::OWNER);
        $variant = ['sku' => $sku, 'name' => 'Bleu', 'amount' => 15000, 'currency' => 'XOF'];

        return (new CreateProduct($this->products, $this->events, $this->clock, $this->uow))($owner, 'Wax', [$variant])->id;
    }

    public function testAProductRoundTripsWithItsVariantsAndPrices(): void
    {
        $id = $this->create(self::SHOP_A);
        $owner = new Actor('0192e3a0-0000-7000-8000-000000000001', self::SHOP_A, Role::OWNER);
        $product = (new GetProduct($this->products, $this->uow))($owner, $id);
        self::assertSame('Wax', $product->name);
        self::assertSame('WAX-1', $product->variants[0]->sku);
        self::assertSame(['amount' => 15000, 'currency' => 'XOF'], $product->variants[0]->price->toArray());
    }

    public function testTheEventIsWrittenToTheOutboxInTheSameTransaction(): void
    {
        $id = $this->create(self::SHOP_A);
        $row = $this->connection->fetchAssociative('SELECT routing_key, envelope, published_at FROM outbox');
        self::assertIsArray($row);
        self::assertSame('catalog.product.created.v1', $row['routing_key']);
        self::assertNull($row['published_at']);
        $envelope = json_decode((string) $row['envelope'], true);
        self::assertSame($id, $envelope['subject']);
        self::assertSame(self::SHOP_A, $envelope['shopid']);
        self::assertSame('catalog', $envelope['source']);
        self::assertSame('1.0', $envelope['specversion']);
    }

    public function testARolledBackUseCaseLeavesNeitherDataNorEvent(): void
    {
        $this->create(self::SHOP_A);
        try {
            $this->create(self::SHOP_A); // same reference: refused inside the transaction
            self::fail('expected a duplicate');
        } catch (AlreadyExists) {
        }
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM outbox'));
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM products'));
    }

    public function testRowLevelSecurityHidesOtherShopsEvenWithoutAWhereClause(): void
    {
        $this->create(self::SHOP_A);
        $b = $this->create(self::SHOP_B, 'WAX-1'); // the same reference is fine in another shop

        $seen = $this->uow->transactional(self::SHOP_A, fn (): int => (int) $this->connection->fetchOne('SELECT count(*) FROM products'));
        self::assertSame(1, $seen, 'a bare SELECT only sees the scoped shop');

        $owner = new Actor('0192e3a0-0000-7000-8000-000000000001', self::SHOP_A, Role::OWNER);
        $this->expectException(NotFound::class);
        (new GetProduct($this->products, $this->uow))($owner, $b);
    }

    public function testWithoutAShopScopeNothingIsVisibleAndNothingCanBeWritten(): void
    {
        $this->create(self::SHOP_A);
        $count = $this->connection->fetchOne('SELECT count(*) FROM products');
        self::assertSame(0, (int) $count, 'fail closed outside a unit of work');

        $this->expectException(\Throwable::class);
        $this->connection->executeStatement(
            "INSERT INTO products (id, shop_id, name, created_at) VALUES ('0192e3a0-0000-7000-8000-0000000000f1', ?, 'x', now())",
            [self::SHOP_A],
        );
    }

    public function testAShopCannotWriteRowsForAnotherShop(): void
    {
        $this->expectException(\Throwable::class);
        $this->uow->transactional(self::SHOP_A, fn () => $this->connection->executeStatement(
            "INSERT INTO products (id, shop_id, name, created_at) VALUES ('0192e3a0-0000-7000-8000-0000000000f2', ?, 'x', now())",
            [self::SHOP_B],
        ));
    }

    public function testListIsNewestFirstAndBounded(): void
    {
        $this->create(self::SHOP_A, 'A1');
        $this->create(self::SHOP_A, 'A2');
        $this->create(self::SHOP_A, 'A3');
        $owner = new Actor('0192e3a0-0000-7000-8000-000000000001', self::SHOP_A, Role::OWNER);
        $list = (new ListProducts($this->products, $this->uow))($owner, 2);
        self::assertCount(2, $list);
        self::assertSame(['A3'], $list[0]->skus());
    }

    public function testTheDatabaseConstraintBacksUpTheReferenceRule(): void
    {
        $this->create(self::SHOP_A);
        $this->expectException(AlreadyExists::class);
        // bypass the application check: two concurrent requests would both pass it
        $other = \Gnango\Catalog\Domain\Product::create(
            self::SHOP_A,
            'Other',
            [\Gnango\Catalog\Domain\Variant::create('WAX-1', null, \Gnango\Kernel\Money\Money::of(1, 'XOF'))],
            $this->clock->now(),
        );
        $this->uow->transactional(self::SHOP_A, fn () => $this->products->add($other));
    }

    public function testTheMigratorIsIdempotentAndRefusesEditedMigrations(): void
    {
        $migrator = new Migrator($this->connection);
        self::assertSame([], $migrator->migrate(dirname(__DIR__, 2).'/migrations'));

        $dir = sys_get_temp_dir().'/mig_'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/0001_initial.sql', 'SELECT 1');
        $this->connection->executeStatement('DELETE FROM schema_migrations WHERE version = ?', ['0001_initial']);
        $migrator->migrate($dir);
        file_put_contents($dir.'/0001_initial.sql', 'SELECT 2');
        try {
            $this->expectException(\RuntimeException::class);
            $migrator->migrate($dir);
        } finally {
            unlink($dir.'/0001_initial.sql');
            rmdir($dir);
        }
    }
}
