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
        [$status, $shop] = $this->call('POST', '/api/v1/shops', ['name' => 'Boutique Awa', 'currency' => 'XOF'], $this->as('admin'));
        self::assertSame(201, $status);
        self::assertSame('XOF', $shop['currency']);
        self::assertSame('account.shop.created.v1', $this->events()->published()[0]->type());

        [$status, $read] = $this->call('GET', '/api/v1/shops/'.$shop['id'], null, $this->as('admin'));
        self::assertSame([200, $shop['id']], [$status, $read['id']]);
    }

    public function testOnlyTheAdminOpensShopsAndAnonymousCallsAreRefused(): void
    {
        $body = ['name' => 'Boutique Awa', 'currency' => 'XOF'];
        [$status, $error] = $this->call('POST', '/api/v1/shops', $body, $this->as('owner', '0192e3a0-0000-7000-8000-0000000000aa'));
        self::assertSame([403, 'PERMISSION_DENIED'], [$status, $error['code']]);
        [$status] = $this->call('POST', '/api/v1/shops', $body);
        self::assertSame(403, $status);
    }

    public function testValidationErrorsAreStable(): void
    {
        [$status, $error] = $this->call('POST', '/api/v1/shops', ['name' => 'A', 'currency' => 'XOF'], $this->as('admin'));
        self::assertSame([422, 'INVALID_VALUE'], [$status, $error['code']]);
        self::assertSame('name', $error['details']['field']);
    }

    public function testAnOwnerSeesOnlyTheirOwnShop(): void
    {
        [, $shop] = $this->call('POST', '/api/v1/shops', ['name' => 'Boutique Awa', 'currency' => 'XOF'], $this->as('admin'));
        [$status] = $this->call('GET', '/api/v1/shops/'.$shop['id'], null, $this->as('owner', $shop['id']));
        self::assertSame(200, $status);
        [$status, $error] = $this->call('GET', '/api/v1/shops/'.$shop['id'], null, $this->as('owner', '0192e3a0-0000-7000-8000-0000000000bb'));
        self::assertSame([404, 'NOT_FOUND'], [$status, $error['code']]);
    }
}
