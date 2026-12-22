<?php

declare(strict_types=1);

namespace Gnango\Catalog\Tests;

use Gnango\Catalog\Kernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Tests\ApiTestCase;

final class CatalogApiTest extends ApiTestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const OTHER = '0192e3a0-0000-7000-8000-0000000000a2';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    /** @return array<string, mixed> */
    private function wax(string $sku = 'WAX-1'): array
    {
        return ['name' => 'Wax Hollandais', 'variants' => [['sku' => $sku, 'name' => 'Bleu', 'price' => ['amount' => 15000, 'currency' => 'XOF']]]];
    }

    public function testTheOwnerCreatesAndReadsAProduct(): void
    {
        [$status, $product] = $this->call('POST', '/api/v1/products', $this->wax(), $this->as('owner', self::SHOP));
        self::assertSame(201, $status);
        self::assertSame('WAX-1', $product['variants'][0]['sku']);
        self::assertSame('catalog.product.created.v1', $this->events()->published()[0]->type());

        [$status, $read] = $this->call('GET', '/api/v1/products/'.$product['id'], null, $this->as('vendor', self::SHOP));
        self::assertSame([200, 'Wax Hollandais'], [$status, $read['name']]);
        [, $list] = $this->call('GET', '/api/v1/products', null, $this->as('vendor', self::SHOP));
        self::assertCount(1, $list['items']);
    }

    public function testAVendorCannotCreateAndAnAdminHasNoShop(): void
    {
        [$status, $error] = $this->call('POST', '/api/v1/products', $this->wax(), $this->as('vendor', self::SHOP));
        self::assertSame([403, 'PERMISSION_DENIED'], [$status, $error['code']]);
        [$status] = $this->call('GET', '/api/v1/products', null, $this->as('admin'));
        self::assertSame(403, $status);
    }

    public function testShopsNeverSeeEachOthersProducts(): void
    {
        [, $product] = $this->call('POST', '/api/v1/products', $this->wax(), $this->as('owner', self::SHOP));
        [$status, $error] = $this->call('GET', '/api/v1/products/'.$product['id'], null, $this->as('owner', self::OTHER));
        self::assertSame([404, 'NOT_FOUND'], [$status, $error['code']]);
        [, $list] = $this->call('GET', '/api/v1/products', null, $this->as('owner', self::OTHER));
        self::assertSame([], $list['items']);
        // the same reference can exist in another shop
        [$status] = $this->call('POST', '/api/v1/products', $this->wax(), $this->as('owner', self::OTHER));
        self::assertSame(201, $status);
    }

    public function testAReferenceIsUniqueInAShop(): void
    {
        $this->call('POST', '/api/v1/products', $this->wax(), $this->as('owner', self::SHOP));
        [$status, $error] = $this->call('POST', '/api/v1/products', $this->wax('wax-1'), $this->as('owner', self::SHOP));
        self::assertSame([409, 'ALREADY_EXISTS'], [$status, $error['code']]);
    }

    public function testBadInputGivesStableErrors(): void
    {
        [$status, $error] = $this->call('POST', '/api/v1/products', ['name' => 'Wax', 'variants' => []], $this->as('owner', self::SHOP));
        self::assertSame([422, 'INVALID_VALUE'], [$status, $error['code']]);
        $bad = ['name' => 'Wax', 'variants' => [['sku' => 'A', 'price' => ['amount' => 100, 'currency' => 'ABC']]]];
        [$status, $error] = $this->call('POST', '/api/v1/products', $bad, $this->as('owner', self::SHOP));
        self::assertSame([422, 'currency'], [$status, $error['details']['field']]);
    }
}
