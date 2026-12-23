<?php

declare(strict_types=1);

namespace Gnango\Account\Tests;

use Gnango\Account\Kernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Tests\ApiTestCase;

final class AccountApiTest extends ApiTestCase
{
    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    public function testHealth(): void
    {
        [$status, $body] = $this->call('GET', '/health');
        self::assertSame(200, $status);
        self::assertSame('account', $body['service']);
    }

    public function testAnAdminOpensAShopAndTheEventIsPublished(): void
    {
        [$status, $shop] = $this->call('POST', '/api/v1/shops', ['name' => 'Boutique Awa', 'country' => 'SN'], $this->as('admin'));
        self::assertSame(201, $status);
        self::assertSame('XOF', $shop['currency']);
        self::assertSame('account.shop.created.v1', $this->events()->published()[0]->type());

        [$status, $read] = $this->call('GET', '/api/v1/shops/'.$shop['id'], null, $this->as('admin'));
        self::assertSame([200, $shop['id']], [$status, $read['id']]);
    }

    public function testOnlyTheAdminOpensShopsAndAnonymousCallsAreRefused(): void
    {
        $body = ['name' => 'Boutique Awa', 'country' => 'SN'];
        [$status, $error] = $this->call('POST', '/api/v1/shops', $body, $this->as('owner', '0192e3a0-0000-7000-8000-0000000000aa'));
        self::assertSame([403, 'PERMISSION_DENIED'], [$status, $error['code']]);
        [$status, $error] = $this->call('POST', '/api/v1/shops', $body);
        self::assertSame([401, 'UNAUTHENTICATED'], [$status, $error['code']]);
    }

    public function testValidationErrorsAreStable(): void
    {
        [$status, $error] = $this->call('POST', '/api/v1/shops', ['name' => 'A', 'country' => 'SN'], $this->as('admin'));
        self::assertSame([422, 'INVALID_VALUE'], [$status, $error['code']]);
        self::assertSame('name', $error['details']['field']);
    }

    public function testAnOwnerSeesOnlyTheirOwnShop(): void
    {
        [, $shop] = $this->call('POST', '/api/v1/shops', ['name' => 'Boutique Awa', 'country' => 'SN'], $this->as('admin'));
        [$status] = $this->call('GET', '/api/v1/shops/'.$shop['id'], null, $this->as('owner', $shop['id']));
        self::assertSame(200, $status);
        [$status, $error] = $this->call('GET', '/api/v1/shops/'.$shop['id'], null, $this->as('owner', '0192e3a0-0000-7000-8000-0000000000bb'));
        self::assertSame([404, 'NOT_FOUND'], [$status, $error['code']]);
    }

    public function testAShopOpensOnTheDemoAndTellsItsSubscription(): void
    {
        [, $shop] = $this->call('POST', '/api/v1/shops', ['name' => 'Boutique Awa', 'country' => 'SN'], $this->as('admin'));
        self::assertSame(['starter', 'trial', false, 1], [$shop['subscription']['plan'], $shop['subscription']['status'], $shop['subscription']['blocked'], $shop['subscription']['version']]);
        self::assertSame(['account.shop.created.v1', 'account.subscription.changed.v1'], array_map(static fn ($e): string => $e->type(), $this->events()->published()));
    }

    public function testOnlyAnAdministratorChangesTheSubscriptionAndTheWholeStateIsPublished(): void
    {
        [, $shop] = $this->call('POST', '/api/v1/shops', ['name' => 'Boutique Awa', 'country' => 'SN'], $this->as('admin'));
        $url = '/api/v1/shops/'.$shop['id'].'/subscription';
        $body = ['plan' => 'business', 'status' => 'active', 'ends_at' => '2027-01-31T23:59:59+00:00', 'stripe_account_id' => 'acct_1', 'spi_merchant_id' => 'spi-1'];

        [$status] = $this->call('PUT', $url, $body, $this->as('owner', $shop['id']));
        self::assertSame(403, $status);
        [$status, $changed] = $this->call('PUT', $url, $body, $this->as('admin'));
        self::assertSame([200, 'business', 2, 'acct_1'], [$status, $changed['subscription']['plan'], $changed['subscription']['version'], $changed['subscription']['stripe_account_id']]);
        $event = $this->events()->published()[2];
        self::assertSame('account.subscription.changed.v1', $event->type());
        self::assertSame(2, $event->aggregateVersion());
        self::assertContains('analytics', $event->data()['features']);
        self::assertSame([null, null, 'spi-1'], [$event->data()['max_users'], $event->data()['max_products'], $event->data()['spi_merchant_id']]);

        [, $again] = $this->call('PUT', $url, $body, $this->as('admin'));
        self::assertSame(3, $again['subscription']['version'], 'the same call again re-sends the state');
        [, $read] = $this->call('GET', '/api/v1/shops/'.$shop['id'], null, $this->as('owner', $shop['id']));
        self::assertSame('business', $read['subscription']['plan']);
    }

    public function testASubscriptionChangeIsValidated(): void
    {
        [, $shop] = $this->call('POST', '/api/v1/shops', ['name' => 'Boutique Awa', 'country' => 'SN'], $this->as('admin'));
        $url = '/api/v1/shops/'.$shop['id'].'/subscription';
        foreach ([['plan' => 'gold', 'status' => 'active'], ['plan' => 'business', 'status' => 'late'], ['plan' => 'business', 'status' => 'active', 'ends_at' => 'someday'], ['plan' => 'business', 'status' => 'active', 'stripe_account_id' => 'sk_live secret!']] as $body) {
            [$status, $error] = $this->call('PUT', $url, $body, $this->as('admin'));
            self::assertSame([422, 'INVALID_VALUE'], [$status, $error['code']], json_encode($body));
        }
        [$status] = $this->call('PUT', '/api/v1/shops/0192e3a0-0000-7000-8000-0000000000bb/subscription', ['plan' => 'business', 'status' => 'active'], $this->as('admin'));
        self::assertSame(404, $status);
    }
}
