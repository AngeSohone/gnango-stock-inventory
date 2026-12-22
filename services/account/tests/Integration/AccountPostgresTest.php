<?php

declare(strict_types=1);

namespace Gnango\Account\Tests\Integration;

use Doctrine\DBAL\Connection;
use Gnango\Account\Application\Authorize;
use Gnango\Account\Application\Billing;
use Gnango\Account\Application\ChangeMember;
use Gnango\Account\Application\CreateShop;
use Gnango\Account\Application\GetShop;
use Gnango\Account\Application\Integrations;
use Gnango\Account\Application\Invitations;
use Gnango\Account\Application\InviteMember;
use Gnango\Account\Application\MyShops;
use Gnango\Account\Application\PayoutAccounts;
use Gnango\Account\Application\PlatformShops;
use Gnango\Account\Application\UpdateShop;
use Gnango\Account\Domain\ProfilePatch;
use Gnango\Account\Infrastructure\Connect\FakeConnect;
use Gnango\Account\Infrastructure\Connect\NoProvisioner;
use Gnango\Account\Infrastructure\DbalIntegrationRepository;
use Gnango\Account\Infrastructure\DbalInvitationRepository;
use Gnango\Account\Infrastructure\DbalPlanCatalogue;
use Gnango\Account\Infrastructure\DbalShopRepository;
use Gnango\Account\Infrastructure\DbalSubscriptionPaymentRepository;
use Gnango\Account\Infrastructure\Mail\RecordingMailer;
use Gnango\Account\Infrastructure\SandboxPlanGateway;
use Gnango\Account\Infrastructure\SodiumSecretBox;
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
        $this->connection->executeStatement('TRUNCATE shops, shop_members, invitations, subscription_payments, plan_settings, platform_integrations, outbox');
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
        $change = new \Gnango\Account\Application\ChangeSubscription($this->shops, new OutboxEventBus($this->connection, $this->clock, 'account'), $this->uow, new \Gnango\Account\Infrastructure\InMemoryPlanCatalogue(), $this->clock);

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
        (new \Gnango\Account\Application\ChangeSubscription($this->shops, new OutboxEventBus($this->connection, $this->clock, 'account'), $this->uow, new \Gnango\Account\Infrastructure\InMemoryPlanCatalogue(), $this->clock))($owner, $id, \Gnango\Account\Domain\Plan::BUSINESS, \Gnango\Account\Domain\SubscriptionStatus::ACTIVE, null, null, null, null);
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

    private function billing(): Billing
    {
        $plans = new DbalPlanCatalogue($this->connection);

        return new Billing(new DbalShopRepository($this->connection, $plans), new DbalSubscriptionPaymentRepository($this->connection), new SandboxPlanGateway('http://localhost:5173', true), $plans, $this->bus(), $this->clock, $this->uow, true);
    }

    public function testAPlanPaymentExtendsThePeriodOnceEvenIfTheProviderCallsTwice(): void
    {
        $shop = $this->selfService();
        $owner = new Actor(self::OWNER, $shop->id, Role::OWNER);
        $billing = $this->billing();

        $payment = $billing->start($owner, \Gnango\Account\Domain\Plan::STANDARD, 12);
        self::assertSame(180000, $payment->amount->amount);
        self::assertStringStartsWith('http://localhost:5173/billing/sandbox/', (string) $payment->checkoutUrl());
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT count(*) FROM outbox WHERE routing_key = 'account.subscription.paid.v1'"), 'starting pays nothing');

        $billing->confirm($shop->id, $payment->id, true);
        $billing->confirm($shop->id, $payment->id, true);
        $found = $this->uow->transactional($shop->id, fn () => $this->shops->get($shop->id));
        self::assertSame(['standard', 'active', '2027-12-05', '2026-12-05', 2], [$found?->plan()->value, $found?->status()->value, $found?->endsAt()?->format('Y-m-d'), $found?->periodStart()?->format('Y-m-d'), $found?->subscriptionVersion()]);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM outbox WHERE routing_key = 'account.subscription.paid.v1'"));
        $changes = $this->connection->fetchFirstColumn("SELECT envelope->>'aggregateversion' FROM outbox WHERE routing_key = 'account.subscription.changed.v1' ORDER BY (envelope->>'aggregateversion')::int");
        self::assertSame(['1', '2'], $changes, 'the version moved from 1 to 2 once');

        $overview = $billing->overview($owner);
        self::assertSame(['paid', 'spi', true], [$overview['payments'][0]['status'], $overview['method'], $overview['online']]);
        self::assertNull($overview['payments'][0]['checkout_url']);
    }

    public function testAShopSeesItsOwnPaymentsOnly(): void
    {
        $a = $this->selfService();
        $b = $this->selfService('Boutique B', self::VENDOR, 'b@example.com');
        $billing = $this->billing();
        $payment = $billing->start(new Actor(self::OWNER, $a->id, Role::OWNER), \Gnango\Account\Domain\Plan::BUSINESS, 1);

        self::assertSame([], $billing->overview(new Actor(self::VENDOR, $b->id, Role::OWNER))['payments']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM subscription_payments'), 'no scope, nothing');
        $this->expectException(NotFound::class);
        $billing->confirm($b->id, $payment->id, true); // another shop's payment
    }

    public function testASuspensionAndTheFeatureSwitchesSurviveAReload(): void
    {
        $shop = $this->selfService();
        $platform = new \Gnango\Account\Application\Platform($this->shops, new DbalSubscriptionPaymentRepository($this->connection), new DbalPlanCatalogue($this->connection), $this->bus(), $this->clock, $this->uow);
        $admin = $this->admin();
        (new \Gnango\Account\Application\ChangeSubscription($this->shops, $this->bus(), $this->uow, new DbalPlanCatalogue($this->connection), $this->clock))($admin, $shop->id, \Gnango\Account\Domain\Plan::STANDARD, \Gnango\Account\Domain\SubscriptionStatus::ACTIVE, new \DateTimeImmutable('2027-01-05T10:00:00+00:00'), null, null, null, ['analytics' => true], new \DateTimeImmutable('2026-12-05T10:00:00+00:00'));
        $platform->suspend($admin, $shop->id, \Gnango\Account\Domain\SuspensionReason::NON_PAYMENT, 'Facture de novembre');

        $found = $this->uow->transactional($shop->id, fn () => $this->shops->get($shop->id));
        self::assertSame(['suspended', 'non_payment', 'Facture de novembre', ['analytics' => true], '2026-12-05'], [$found?->status()->value, $found?->suspension()?->reason->value, $found?->suspension()?->note, $found?->overrides(), $found?->periodStart()?->format('Y-m-d')]);
        $decision = (new Authorize($this->shops, $this->clock, $this->uow))(self::OWNER, $shop->id);
        self::assertSame([true, 'suspended', []], [$decision['blocked'], $decision['status'], $decision['features']]);

        $platform->recordPayment($admin, $shop->id, \Gnango\Account\Domain\Plan::STANDARD, 1, \Gnango\Account\Domain\PaymentMethod::CASH, null, 'caisse 12');
        $found = $this->uow->transactional($shop->id, fn () => $this->shops->get($shop->id));
        self::assertSame(['active', null], [$found?->status()->value, $found?->suspension()]);
        self::assertSame(['caisse 12'], array_map(static fn ($p): ?string => $p->reference, $platform->paymentsOf($admin, $shop->id)));
    }

    public function testThePlansAnAdministratorEditedAreStoredAndRead(): void
    {
        $platform = new \Gnango\Account\Application\Platform($this->shops, new DbalSubscriptionPaymentRepository($this->connection), new DbalPlanCatalogue($this->connection), $this->bus(), $this->clock, $this->uow);
        self::assertSame(15000, (new DbalPlanCatalogue($this->connection))->spec(\Gnango\Account\Domain\Plan::STANDARD)->prices['XOF'], 'the defaults of the code');

        $platform->updatePlan($this->admin(), \Gnango\Account\Domain\Plan::STANDARD, ['social.share', 'analytics'], 9, null, ['XOF' => 20000, 'EUR' => 3000]);
        $fresh = new DbalPlanCatalogue($this->connection); // another process
        self::assertSame([['social.share', 'analytics'], 9, null, 20000], [$fresh->spec(\Gnango\Account\Domain\Plan::STANDARD)->features, $fresh->spec(\Gnango\Account\Domain\Plan::STANDARD)->maxUsers, $fresh->spec(\Gnango\Account\Domain\Plan::STANDARD)->maxProducts, $fresh->spec(\Gnango\Account\Domain\Plan::STANDARD)->prices['XOF']]);
        self::assertSame(35000, $fresh->spec(\Gnango\Account\Domain\Plan::BUSINESS)->prices['XOF'], 'a plan never edited keeps its defaults');
        $platform->updatePlan($this->admin(), \Gnango\Account\Domain\Plan::STANDARD, ['social.share'], 3, 10, ['XOF' => 1]);
        self::assertSame(3, (new DbalPlanCatalogue($this->connection))->spec(\Gnango\Account\Domain\Plan::STANDARD)->maxUsers, 'saving again replaces');
        $this->expectException(PermissionDenied::class);
        $platform->updatePlan(new Actor(self::OWNER, null, Role::OWNER), \Gnango\Account\Domain\Plan::STANDARD, [], null, null, ['XOF' => 1]);
    }

    public function testTheEarningsAreReadAcrossShopsByTheDayTheMoneyArrived(): void
    {
        $a = $this->selfService();
        $b = $this->selfService('Boutique B', self::VENDOR, 'b@example.com');
        $platform = new \Gnango\Account\Application\Platform($this->shops, new DbalSubscriptionPaymentRepository($this->connection), new DbalPlanCatalogue($this->connection), $this->bus(), $this->clock, $this->uow);
        $platform->recordPayment($this->admin(), $a->id, \Gnango\Account\Domain\Plan::STANDARD, 1, \Gnango\Account\Domain\PaymentMethod::CASH, null, null);
        $platform->recordPayment($this->admin(), $b->id, \Gnango\Account\Domain\Plan::BUSINESS, 2, \Gnango\Account\Domain\PaymentMethod::MOBILE_MONEY, null, null);

        $report = $platform->earnings($this->admin(), new \DateTimeImmutable('2026-12-01T00:00:00+00:00'), new \DateTimeImmutable('2026-12-06T00:00:00+00:00'));
        self::assertSame([[2, 85000, 12966, 72034]], array_map(static fn (array $t): array => [$t['payments'], $t['gross'], $t['vat'], $t['net']], $report['totals']));
        $empty = $platform->earnings($this->admin(), new \DateTimeImmutable('2026-12-06T00:00:00+00:00'), new \DateTimeImmutable('2026-12-07T00:00:00+00:00'));
        self::assertSame([], $empty['lines']);
    }

    public function testAPendingPayoutAccountSurvivesAReloadAndTheLinkActivatesItOnce(): void
    {
        $shop = $this->selfService();
        $mailer = new RecordingMailer();
        $mailer->enabled = true;
        $connect = new FakeConnect();
        $payouts = new PayoutAccounts($this->shops, $this->bus(), $this->clock, $this->uow, $mailer, $connect, $connect, 'https://app.test');
        $owner = new Actor(self::OWNER, $shop->id, Role::OWNER);

        $payouts->submit($owner, 'SPI-AWA-0001', 1);
        $found = $this->uow->transactional($shop->id, fn () => $this->shops->get($shop->id));
        self::assertSame([null, 'spi', 'SPI-AWA-0001'], [$found?->spiMerchantId(), $found?->pendingPayout()?->provider, $found?->pendingPayout()?->accountId]);
        self::assertStringNotContainsString('SPI-AWA-0001', (string) $this->connection->fetchOne('SELECT pending_hash FROM shops WHERE id = ?', [$shop->id]), 'only a hash of the link secret is stored');
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM outbox WHERE routing_key = 'account.payout_account.submitted.v1'"));

        $token = substr($mailer->sent[0]['link'], strlen('https://app.test/payout/confirm/'));
        $payouts->confirm($token);
        $active = $this->uow->transactional($shop->id, fn () => $this->shops->get($shop->id));
        self::assertSame(['SPI-AWA-0001', null], [$active?->spiMerchantId(), $active?->pendingPayout()]);
        $this->expectException(\Gnango\Kernel\Error\InvalidValue::class);
        $payouts->confirm($token);
    }

    public function testStripeOnboardingAndPaypalSurviveAReload(): void
    {
        $create = new CreateShop($this->shops, $this->bus(), $this->clock, $this->uow, selfService: true);
        $shop = $create(new Identity(self::OWNER, 'awa@example.com', null, true, false), 'Boutique France', 'FR', 'EUR');
        $connect = new FakeConnect();
        $payouts = new PayoutAccounts($this->shops, $this->bus(), $this->clock, $this->uow, new RecordingMailer(), $connect, $connect);
        $owner = new Actor(self::OWNER, $shop->id, Role::OWNER);

        $payouts->startStripe($owner);
        $found = $this->uow->transactional($shop->id, fn () => $this->shops->get($shop->id));
        self::assertNotNull($found?->stripeOnboardingId());
        self::assertNull($found?->stripeAccountId());
        $connect->stripeReady = true;
        $payouts->finishStripe($owner);
        $connect->paypalMerchant = 'ABCD1234EFGH';
        $connect->paypalReady = true;
        $payouts->finishPaypal($owner);

        $found = $this->uow->transactional($shop->id, fn () => $this->shops->get($shop->id));
        self::assertSame([$found?->stripeOnboardingId(), 'ABCD1234EFGH'], [$found?->stripeAccountId(), $found?->paypalMerchantId()]);
    }

    public function testIntegrationSecretsAreSealedAtRestAndComeBackOnlyForTheAdaptersThatNeedThem(): void
    {
        $box = new SodiumSecretBox([base64_encode(random_bytes(32))]);
        $integrations = new Integrations(new DbalIntegrationRepository($this->connection), $box, $this->bus(), $this->clock, $this->uow);
        $admin = $this->admin();

        $integrations->configure($admin, 'stripe', null, \Gnango\Account\Domain\IntegrationEnvironment::SANDBOX, true, ['publishable_key' => 'pk_test_51AbcdefGhij'], ['secret_key' => 'sk_test_51AbcdefGhijKLMN4242', 'webhook_secret' => 'whsec_abcdefghij1234']);
        $stored = (string) $this->connection->fetchOne("SELECT secrets::text FROM platform_integrations WHERE provider = 'stripe'");
        self::assertStringNotContainsString('51AbcdefGhijKLMN', $stored);
        self::assertStringContainsString('sk_test_…4242', $stored);

        $found = $integrations->get($admin, 'stripe');
        self::assertSame([1, true, []], [$found->version(), $found->enabled(), $found->missing()]);
        self::assertSame('sk_test_51AbcdefGhijKLMN4242', $integrations->credentials(\Gnango\Account\Domain\Provider::STRIPE)['secret_key'] ?? null);
        self::assertNull($integrations->credentials(\Gnango\Account\Domain\Provider::SPI), 'an unconfigured integration gives nothing');

        $integrations->configure($admin, 'stripe', 1, null, false);
        self::assertNull($integrations->credentials(\Gnango\Account\Domain\Provider::STRIPE), 'a disabled integration gives nothing');
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT version FROM platform_integrations WHERE provider = 'stripe'"));
        self::assertCount(5, $integrations->list($admin));
    }

    public function testAnAdministratorOpensAShopForAnOwnerSeesEveryShopAndRepublishesThem(): void
    {
        $platform = new PlatformShops($this->shops, new DbalInvitationRepository($this->connection), new DbalPlanCatalogue($this->connection), $this->bus(), $this->clock, $this->uow, new RecordingMailer(), new NoProvisioner());
        $admin = $this->admin();

        [$overview, $invitation] = $platform->createForOwner($admin, 'Boutique Awa', 'SN', 'awa@example.com');
        $platform->createForOwner($admin, 'Atelier Fatou', 'FR', 'fatou@example.com');
        self::assertSame(['business', 'active', 'awa@example.com'], [$overview->shop->plan()->value, $overview->shop->status()->value, $overview->pending[0]->email]);

        $all = $platform->list($admin);
        self::assertSame(['Boutique Awa', 'Atelier Fatou'], array_map(static fn ($o): string => $o->shop->name(), $all), 'every shop, across tenants');
        self::assertSame(['Atelier Fatou'], array_map(static fn ($o): string => $o->shop->name(), $platform->list($admin, 'FATOU@')));
        self::assertSame($invitation->token, $platform->get($admin, $overview->shop->id)->pending[0]->token, 'the pending invitation is stored');

        $changed = $platform->changeSubscription($admin, $overview->shop->id, $overview->shop->subscriptionVersion(), \Gnango\Account\Domain\Plan::STANDARD, null, null, null, ['analytics' => true], [true, 'MERCH-SN-0042'], null);
        self::assertSame(['standard', 'MERCH-SN-0042', ['analytics' => true]], [$changed->shop->plan()->value, $changed->shop->spiMerchantId(), $changed->shop->overrides()]);

        $before = (int) $this->connection->fetchOne('SELECT count(*) FROM outbox');
        self::assertSame(2, $platform->republishAll($admin));
        self::assertSame($before + 4, (int) $this->connection->fetchOne('SELECT count(*) FROM outbox'), 'a profile and a subscription announcement per shop');
    }
}
