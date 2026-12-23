<?php

declare(strict_types=1);

namespace Gnango\Tests\Integration;

use Gnango\Account\Application\ChangeSubscription;
use Gnango\Account\Application\CreateShop;
use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\SubscriptionStatus;
use Gnango\Account\Infrastructure\DbalShopRepository;
use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Messaging\BrokerConsumer;
use Gnango\Kernel\Messaging\BrokerPublisher;
use Gnango\Kernel\Messaging\DbalInbox;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Messaging\OutboxRelay;
use Gnango\Kernel\Persistence\ConnectionFactory;
use Gnango\Kernel\Persistence\DbalUnitOfWork;
use Gnango\Kernel\Persistence\OutboxEventBus;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Identity;
use Gnango\Kernel\Security\Role;
use Gnango\Kernel\Tests\TestDatabases;
use Gnango\Sales\Application\OnShopChanged;
use Gnango\Sales\Application\OnSubscriptionChanged;
use Gnango\Sales\Application\Projections;
use Gnango\Sales\Infrastructure\DbalAvailabilityRepository;
use Gnango\Sales\Infrastructure\DbalCategoryRepository;
use Gnango\Sales\Infrastructure\DbalOrderRepository;
use Gnango\Sales\Infrastructure\DbalProductRepository;
use Gnango\Sales\Infrastructure\DbalShopRepository as SalesShops;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** account publishes the plan and the approved payout accounts, sales learns them through the broker. */
#[Group('integration')]
final class AccountToSalesTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (TestDatabases::url() === null) {
            self::markTestSkipped('TEST_DATABASE_URL is not set');
        }
    }

    public static function tearDownAfterClass(): void
    {
        TestDatabases::dropAll();
    }

    public function testSalesLearnsThePlanAndThePayoutAccountsOfAShop(): void
    {
        $account = ConnectionFactory::create(TestDatabases::create('e2e_account2', dirname(__DIR__, 2).'/services/account/migrations'));
        $sales = ConnectionFactory::create(TestDatabases::create('e2e_sales2', dirname(__DIR__, 2).'/services/sales/migrations'));
        $events = ConnectionFactory::create(TestDatabases::create('e2e_events2'));
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));

        $salesUow = new DbalUnitOfWork($sales);
        $profiles = new SalesShops($sales);
        $projections = new Projections($profiles, new DbalCategoryRepository($sales), new DbalProductRepository($sales), new DbalAvailabilityRepository($sales), new DbalOrderRepository($sales));
        $registry = new HandlerRegistry(
            ['account.shop.created.v1' => new OnShopChanged($projections), 'account.subscription.changed.v1' => new OnSubscriptionChanged($projections), 'account.shop.updated.v1' => new OnShopChanged($projections)],
            $salesUow,
            new DbalInbox($sales),
            'sales',
        );
        $consumer = new BrokerConsumer($events, 'sales', $registry->callables(), retryDelay: 0.0);
        $consumer->start();

        $admin = new Identity('0192e3a0-0000-7000-8000-0000000000ad', null, null, false, true);
        $adminActor = new Actor('0192e3a0-0000-7000-8000-0000000000ad', null, Role::ADMIN);
        $bus = new OutboxEventBus($account, $clock, 'account');
        $accountUow = new DbalUnitOfWork($account);
        $shop = (new CreateShop(new DbalShopRepository($account), $bus, $clock, $accountUow))($admin, 'Boutique Awa', 'FR', 'EUR');
        $relay = new OutboxRelay($account, new BrokerPublisher($events));
        self::assertSame(2, $relay->runOnce());
        self::assertSame(2, $consumer->runOnce());

        $known = $salesUow->transactional($shop->id, fn () => $profiles->get($shop->id));
        self::assertSame([['social.share', 'social.facebook', 'social.whatsapp', 'social.tiktok', 'payments.spi', 'payments.stripe'], false, null], [$known?->features, $known?->blocked, $known?->stripeAccountId], 'the demo has no analysis');
        self::assertNotContains('analytics', $known->features);

        (new ChangeSubscription(new DbalShopRepository($account), $bus, $accountUow, new \Gnango\Account\Infrastructure\InMemoryPlanCatalogue(), $clock))($adminActor, $shop->id, Plan::BUSINESS, SubscriptionStatus::ACTIVE, new \DateTimeImmutable('2027-01-05T10:00:00+00:00'), 'acct_1', null, 'M123');
        self::assertSame(1, $relay->runOnce());
        self::assertSame(1, $consumer->runOnce());
        $known = $salesUow->transactional($shop->id, fn () => $profiles->get($shop->id));
        self::assertSame([true, 'acct_1', 'M123', 2], [in_array('analytics', $known->features ?? [], true), $known?->stripeAccountId, $known?->paypalMerchantId(), $known?->subscriptionVersion]);

        // the owner edits the profile in account: VAT, delivery and PayPal reach what sales charges
        (new \Gnango\Account\Application\UpdateShop(new DbalShopRepository($account), $bus, $accountUow))(new Actor('0192e3a0-0000-7000-8000-0000000000a1', $shop->id, Role::OWNER), 1, new \Gnango\Account\Domain\ProfilePatch(taxBp: 1925, deliveryFee: 1500, paypal: 'pay@example.com'));
        self::assertSame(1, $relay->runOnce());
        self::assertSame(1, $consumer->runOnce());
        $known = $salesUow->transactional($shop->id, fn () => $profiles->get($shop->id));
        self::assertSame([1925, 1500, 'pay@example.com', 'acct_1', true, 'M123'], [$known?->taxBp, $known?->deliveryFee, $known?->manualPayments['paypal'] ?? null, $known?->stripeAccountId, in_array('analytics', $known->features ?? [], true), $known?->paypalMerchantId()], 'the plan survives a profile update');

        (new ChangeSubscription(new DbalShopRepository($account), $bus, $accountUow, new \Gnango\Account\Infrastructure\InMemoryPlanCatalogue(), $clock))($adminActor, $shop->id, Plan::BUSINESS, SubscriptionStatus::SUSPENDED, null, 'acct_1', null, 'M123');
        $relay->runOnce();
        $consumer->runOnce();
        self::assertTrue($salesUow->transactional($shop->id, fn () => $profiles->get($shop->id))?->blocked);
        $account->close();
        $sales->close();
        $events->close();
    }
}
