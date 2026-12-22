<?php

declare(strict_types=1);

namespace Gnango\Catalog\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Catalog\Application\Import\CatalogImport;
use Gnango\Catalog\Application\Import\FileReader;
use Gnango\Catalog\Application\Products;
use Gnango\Catalog\Domain\VariantSpec;
use Gnango\Catalog\Infrastructure\DbalCategoryRepository;
use Gnango\Catalog\Infrastructure\DbalProductRepository;
use Gnango\Catalog\Infrastructure\DbalProviderRepository;
use Gnango\Catalog\Infrastructure\DbalShopSettingsRepository;
use Gnango\Catalog\Infrastructure\XlsxReader;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Error\AlreadyExists;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Money\Money;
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
    private Products $useCases;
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
        $this->connection->executeStatement('TRUNCATE products, variants, categories, providers, shop_settings, outbox CASCADE');
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $this->uow = new DbalUnitOfWork($this->connection);
        $this->products = new DbalProductRepository($this->connection);
        $this->events = new OutboxEventBus($this->connection, $this->clock, 'catalog');
        $settings = new DbalShopSettingsRepository($this->connection);
        foreach ([self::SHOP_A, self::SHOP_B] as $shop) {
            $this->uow->transactional($shop, fn () => $settings->save($shop, 'Shop', 'XOF', null));
        }
        $this->useCases = new Products($this->products, new DbalCategoryRepository($this->connection), new DbalProviderRepository($this->connection), $settings, $this->events, $this->clock, $this->uow);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    private function owner(string $shop): Actor
    {
        return new Actor('0192e3a0-0000-7000-8000-000000000001', $shop, Role::OWNER);
    }

    private function create(string $shop, string $sku = 'WAX-1', string $name = 'Wax', array $details = []): string
    {
        return $this->useCases->create($this->owner($shop), $name, [new VariantSpec([Money::of(15000, 'XOF')], $sku, attributes: ['couleur' => 'bleu'], title: 'Bleu')], $details)->id;
    }

    public function testAProductRoundTripsWithItsVariantsAndPrices(): void
    {
        $id = $this->create(self::SHOP_A, details: ['brand' => 'Vlisco', 'tax_rate' => 18, 'discount' => ['percent' => 10]]);
        $product = $this->useCases->get($this->owner(self::SHOP_A), $id);
        self::assertSame('Wax', $product->name());
        self::assertSame('WAX-1', $product->variants()[0]->sku->value);
        self::assertSame(['amount' => 15000, 'currency' => 'XOF'], $product->variants()[0]->prices['XOF']->toArray());
        self::assertSame(['couleur' => 'bleu'], $product->variants()[0]->attributes);
        self::assertSame(['Vlisco', '18.00', 10], [$product->brand(), $product->taxRate(), $product->discount()['percent'] ?? null]);
    }

    public function testAStaleUpdateIsRefusedByTheDatabaseVersionCheck(): void
    {
        $id = $this->create(self::SHOP_A);
        $first = $this->useCases->get($this->owner(self::SHOP_A), $id);
        $second = $this->useCases->get($this->owner(self::SHOP_A), $id);
        $first->update(['brand' => 'A']);
        $this->uow->transactional(self::SHOP_A, fn () => $this->products->update($first));
        $second->update(['brand' => 'B']);
        $this->expectException(VersionConflict::class);
        $this->uow->transactional(self::SHOP_A, fn () => $this->products->update($second));
    }

    public function testCostsAreSavedWithoutTouchingTheVersion(): void
    {
        $id = $this->create(self::SHOP_A);
        $product = $this->useCases->get($this->owner(self::SHOP_A), $id);
        $product->recordCost($product->variants()[0]->id, Money::of(9000, 'XOF'));
        $this->uow->transactional(self::SHOP_A, fn () => $this->products->saveCosts($product));
        $read = $this->useCases->get($this->owner(self::SHOP_A), $id);
        self::assertSame([1, 9000], [$read->version(), $read->variants()[0]->costPrice?->amount]);
    }

    public function testSearchIgnoresAccentsCaseAndTyposAndFindsCodes(): void
    {
        $this->create(self::SHOP_A, 'WAX-1', 'Wax Vlisco Hollandais');
        $this->create(self::SHOP_A, 'TEE-9', 'Tee-shirt Été', ['brand' => 'Kenzo']);
        $this->create(self::SHOP_B, 'WAX-2', 'Wax Vlisco');
        $find = fn (string $q): array => array_map(static fn ($p): string => $p->name(), $this->useCases->list($this->owner(self::SHOP_A), $q));
        self::assertSame(['Tee-shirt Été'], $find('ete'));
        self::assertSame(['Wax Vlisco Hollandais'], $find('holl'));
        self::assertSame(['Wax Vlisco Hollandais'], $find('vliso'), 'a typo is still found');
        self::assertSame(['Tee-shirt Été'], $find('kenzo'));
        self::assertSame(['Wax Vlisco Hollandais'], $find('wax-'), 'by reference prefix');
        self::assertSame([], $find('zzzzzz'));
        self::assertSame('Wax Vlisco Hollandais', $this->useCases->lookup($this->owner(self::SHOP_A), 'wax-1')->name());
    }

    public function testMigration0003KeepsThePricesOfExistingRows(): void
    {
        // the legacy single price became a prices list in the shop currency
        $id = $this->create(self::SHOP_A);
        $this->connection->executeStatement("SELECT set_config('app.bypass_rls', 'on', false)");
        $prices = json_decode((string) $this->connection->fetchOne('SELECT prices FROM variants WHERE product_id = ?', [$id]), true);
        self::assertSame([['amount' => 15000, 'currency' => 'XOF']], $prices);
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

        $this->expectException(NotFound::class);
        $this->useCases->get($this->owner(self::SHOP_A), $b);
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

    public function testListPaginatesByKeysetAndIsBounded(): void
    {
        foreach (['A1', 'A2', 'A3'] as $sku) {
            $this->create(self::SHOP_A, $sku);
        }
        $first = $this->useCases->list($this->owner(self::SHOP_A), limit: 2);
        self::assertCount(2, $first);
        $rest = $this->useCases->list($this->owner(self::SHOP_A), after: $first[1]->id, limit: 2);
        self::assertCount(1, $rest);
        self::assertNotContains($rest[0]->id, [$first[0]->id, $first[1]->id]);
    }

    public function testTheDatabaseConstraintBacksUpTheReferenceRule(): void
    {
        $this->create(self::SHOP_A);
        $this->expectException(\Throwable::class);
        // bypass the application check: two concurrent requests would both pass it
        $other = \Gnango\Catalog\Domain\Product::create(self::SHOP_A, 'Other', [new VariantSpec([Money::of(1, 'XOF')], 'WAX-1')], $this->clock->now(), \Gnango\Kernel\Money\Currency::XOF);
        $this->uow->transactional(self::SHOP_A, fn () => $this->products->add($other));
    }

    public function testCategoriesAndProvidersAreIsolatedByShop(): void
    {
        $categories = new DbalCategoryRepository($this->connection);
        $providers = new DbalProviderRepository($this->connection);
        $category = \Gnango\Catalog\Domain\Category::create(self::SHOP_A, 'Tissus');
        $provider = \Gnango\Catalog\Domain\Provider::create(self::SHOP_A, 'Grossiste Adjamé', ['contact_name' => 'Moussa']);
        $this->uow->transactional(self::SHOP_A, function () use ($categories, $providers, $category, $provider): void {
            $categories->add($category);
            $providers->add($provider);
        });
        self::assertCount(1, $this->uow->transactional(self::SHOP_A, fn (): array => $categories->all(self::SHOP_A)));
        self::assertCount(0, $this->uow->transactional(self::SHOP_B, fn (): array => $categories->all(self::SHOP_B)));
        self::assertNull($this->uow->transactional(self::SHOP_B, fn () => $providers->get(self::SHOP_B, $provider->id)));
        $found = $this->uow->transactional(self::SHOP_A, fn (): array => $providers->search(self::SHOP_A, 'adjame', null, 10));
        self::assertSame([$provider->id], array_map(static fn ($p): string => $p->id, $found));
        $byContact = $this->uow->transactional(self::SHOP_A, fn (): array => $providers->search(self::SHOP_A, 'mous', null, 10));
        self::assertCount(1, $byContact);
    }

    public function testAnImportIsAppliedInOneTransactionAndAgainUpdatesWithoutAVersionConflict(): void
    {
        $settings = new DbalShopSettingsRepository($this->connection);
        $import = new CatalogImport($this->products, new DbalCategoryRepository($this->connection), new DbalProviderRepository($this->connection), $settings, $this->events, $this->clock, $this->uow);
        $reader = new FileReader(new XlsxReader());
        $file = "Produit;Référence;Prix de vente;Catégorie;Stock\nWax;WAX-1;15000;Tissus;4\nWax;WAX-2;16000;Tissus;\n";
        [, $applied] = $import($this->owner(self::SHOP_A), $reader->read('p.csv', $file), null, true);
        self::assertTrue($applied);
        self::assertCount(1, $this->useCases->list($this->owner(self::SHOP_A)));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM outbox WHERE routing_key = 'catalog.product.opening-stock.v1'"));

        $again = "Produit;Référence;Prix de vente\nWax;WAX-1;17000\nWax;WAX-3;18000\n";
        [, $applied] = $import($this->owner(self::SHOP_A), $reader->read('p.csv', $again), null, true);
        self::assertTrue($applied);
        $product = $this->useCases->list($this->owner(self::SHOP_A))[0];
        self::assertSame([2, 3], [$product->version(), count($product->variants())]);

        $bad = "Produit;Référence;Prix de vente\nBon;OK-1;100\nMauvais;KO;\n";
        [$plan, $applied] = $import($this->owner(self::SHOP_A), $reader->read('p.csv', $bad), null, true);
        self::assertFalse($applied);
        self::assertSame(1, $plan->errors());
        self::assertCount(1, $this->useCases->list($this->owner(self::SHOP_A)), 'nothing of a refused file is written');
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
