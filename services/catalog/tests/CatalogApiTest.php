<?php

declare(strict_types=1);

namespace Gnango\Catalog\Tests;

use Gnango\Catalog\Kernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Tests\ApiTestCase;

final class CatalogApiTest extends ApiTestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const OTHER = '0192e3a0-0000-7000-8000-0000000000a2';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $handlers['account.shop.created.v1'](['id' => 'e-'.uniqid(), 'data' => ['shop_id' => self::SHOP, 'name' => 'Awa', 'currency' => 'XOF']]);
        $handlers['account.shop.created.v1'](['id' => 'e-'.uniqid(), 'data' => ['shop_id' => self::OTHER, 'name' => 'Bob', 'currency' => 'XOF']]);
    }

    /** @return array<string, mixed> */
    private function wax(string $sku = 'WAX-1', string $name = 'Wax Hollandais'): array
    {
        return ['name' => $name, 'brand' => 'Vlisco', 'variants' => [['sku' => $sku, 'title' => 'Bleu', 'prices' => [['amount' => 15000, 'currency' => 'XOF']]]]];
    }

    /** @return array<string, mixed> */
    private function create(?array $body = null, string $shop = self::SHOP): array
    {
        [$status, $product] = $this->call('POST', '/api/v1/products', $body ?? $this->wax(), $this->as('owner', $shop));
        self::assertSame(201, $status, json_encode($product));

        return $product;
    }

    public function testTheOwnerCreatesAndReadsAProduct(): void
    {
        $product = $this->create();
        self::assertSame('WAX-1', $product['variants'][0]['sku']);
        self::assertSame('"1"', $this->responseHeaders['etag'] ?? null);
        self::assertSame('catalog.product.created.v1', $this->events()->published()[0]->type());

        [$status, $read] = $this->call('GET', '/api/v1/products/'.$product['id'], null, $this->as('vendor', self::SHOP));
        self::assertSame([200, 'Wax Hollandais'], [$status, $read['name']]);
        [, $list] = $this->call('GET', '/api/v1/products', null, $this->as('vendor', self::SHOP));
        self::assertCount(1, $list['items']);
        self::assertNull($list['next_cursor']);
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
        $product = $this->create();
        [$status, $error] = $this->call('GET', '/api/v1/products/'.$product['id'], null, $this->as('owner', self::OTHER));
        self::assertSame([404, 'NOT_FOUND'], [$status, $error['code']]);
        [, $list] = $this->call('GET', '/api/v1/products', null, $this->as('owner', self::OTHER));
        self::assertSame([], $list['items']);
        $this->create($this->wax(), self::OTHER); // the same reference can exist in another shop
    }

    public function testAReferenceIsUniqueInAShop(): void
    {
        $this->create();
        [$status, $error] = $this->call('POST', '/api/v1/products', $this->wax('wax-1'), $this->as('owner', self::SHOP));
        self::assertSame([409, 'DUPLICATE_SKU'], [$status, $error['code']]);
    }

    public function testBadInputGivesStableErrors(): void
    {
        [$status, $error] = $this->call('POST', '/api/v1/products', ['name' => 'Wax', 'variants' => []], $this->as('owner', self::SHOP));
        self::assertSame([422, 'INVALID_VALUE'], [$status, $error['code']]);
        $bad = ['name' => 'Wax', 'variants' => [['sku' => 'A', 'prices' => [['amount' => 100, 'currency' => 'ABC']]]]];
        [$status, $error] = $this->call('POST', '/api/v1/products', $bad, $this->as('owner', self::SHOP));
        self::assertSame([422, 'currency'], [$status, $error['details']['field']]);
    }

    public function testThePurchasePriceIsOnlyForTheOwner(): void
    {
        $product = $this->create();
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $handlers['inventory.stock.changed.v1']([
            'id' => 'st-1', 'shopid' => self::SHOP,
            'data' => ['shop_id' => self::SHOP, 'variant_id' => $product['variants'][0]['id'], 'avg_cost' => ['amount' => 9000, 'currency' => 'XOF']],
        ]);
        [, $owner] = $this->call('GET', '/api/v1/products/'.$product['id'], null, $this->as('owner', self::SHOP));
        [, $vendor] = $this->call('GET', '/api/v1/products/'.$product['id'], null, $this->as('vendor', self::SHOP));
        self::assertSame(9000, $owner['variants'][0]['cost_price']['amount']);
        self::assertNull($vendor['variants'][0]['cost_price']);
    }

    public function testChangesNeedTheVersionAndRefuseAStaleOne(): void
    {
        $product = $this->create();
        $url = '/api/v1/products/'.$product['id'];
        [$status, $error] = $this->call('PATCH', $url, ['brand' => 'X'], $this->as('owner', self::SHOP));
        self::assertSame([428, 'PRECONDITION_REQUIRED'], [$status, $error['code']]);

        $headers = $this->as('owner', self::SHOP) + ['If-Match' => '"1"'];
        [$status, $updated] = $this->call('PATCH', $url, ['brand' => 'Hitarget', 'tax_rate' => 18], $headers);
        self::assertSame([200, 2, 'Hitarget'], [$status, $updated['version'], $updated['brand']]);
        [$status, $error] = $this->call('PATCH', $url, ['brand' => 'Y'], $headers); // still version 1
        self::assertSame([409, 'VERSION_CONFLICT'], [$status, $error['code']]);
        self::assertSame('catalog.product.updated.v1', $this->events()->published()[1]->type());
    }

    public function testVariantsAreAddedAndReplaced(): void
    {
        $product = $this->create();
        $url = '/api/v1/products/'.$product['id'].'/variants';
        $headers = $this->as('owner', self::SHOP) + ['If-Match' => '"1"'];
        [$status, $withTwo] = $this->call('POST', $url, ['sku' => 'WAX-2', 'prices' => [['amount' => 16000, 'currency' => 'XOF']], 'attributes' => ['couleur' => 'rouge']], $headers);
        self::assertSame([201, 2], [$status, count($withTwo['variants'])]);
        $second = $withTwo['variants'][1];

        $headers = $this->as('owner', self::SHOP) + ['If-Match' => '"2"'];
        [$status, $changed] = $this->call('PUT', $url.'/'.$second['id'], ['prices' => [['amount' => 17000, 'currency' => 'XOF']], 'min_stock' => 3], $headers);
        self::assertSame(200, $status);
        self::assertSame([17000, 3, 'WAX-2'], [$changed['variants'][1]['prices'][0]['amount'], $changed['variants'][1]['min_stock'], $changed['variants'][1]['sku']]);
    }

    public function testLookupFindsByReferenceBarcodeAndQrCode(): void
    {
        $body = $this->wax();
        $body['variants'][0]['barcode'] = '4006381333931';
        $body['variants'][0]['qr_code'] = 'QR-ABC';
        $product = $this->create($body);
        foreach (['wax-1', 'QR-ABC'] as $code) {
            [$status, $found] = $this->call('GET', '/api/v1/products/lookup?code='.$code, null, $this->as('vendor', self::SHOP));
            self::assertSame([200, $product['id']], [$status, $found['id']], $code);
        }
        [$status] = $this->call('GET', '/api/v1/products/lookup?code=nothing', null, $this->as('vendor', self::SHOP));
        self::assertSame(404, $status);
        [$status, $error] = $this->call('POST', '/api/v1/products', array_merge($this->wax('WAX-9'), ['variants' => [['sku' => 'WAX-9', 'qr_code' => 'QR-ABC', 'prices' => [['amount' => 1, 'currency' => 'XOF']]]]]), $this->as('owner', self::SHOP));
        self::assertSame([409, 'DUPLICATE_QR_CODE'], [$status, $error['code']]);
    }

    public function testListFiltersAndPaginates(): void
    {
        $category = $this->call('POST', '/api/v1/categories', ['name' => 'Tissus'], $this->as('owner', self::SHOP))[1];
        foreach (['A1', 'A2', 'A3'] as $sku) {
            $this->create($this->wax($sku, 'Wax '.$sku) + ($sku === 'A3' ? ['category_id' => $category['id']] : []));
        }
        [, $page] = $this->call('GET', '/api/v1/products?limit=2', null, $this->as('vendor', self::SHOP));
        self::assertCount(2, $page['items']);
        self::assertNotNull($page['next_cursor']);
        [, $rest] = $this->call('GET', '/api/v1/products?limit=2&cursor='.$page['next_cursor'], null, $this->as('vendor', self::SHOP));
        self::assertCount(1, $rest['items']);
        self::assertNull($rest['next_cursor']);
        [, $byCategory] = $this->call('GET', '/api/v1/products?category_id='.$category['id'], null, $this->as('vendor', self::SHOP));
        self::assertCount(1, $byCategory['items']);
        [$status] = $this->call('GET', '/api/v1/products?cursor=garbage', null, $this->as('vendor', self::SHOP));
        self::assertSame(422, $status);
    }

    public function testArchivedProductsLeaveTheDefaultList(): void
    {
        $product = $this->create();
        $headers = $this->as('owner', self::SHOP) + ['If-Match' => '"1"'];
        [$status, $archived] = $this->call('DELETE', '/api/v1/products/'.$product['id'], null, $headers);
        self::assertSame([200, false], [$status, $archived['active']]);
        [, $list] = $this->call('GET', '/api/v1/products', null, $this->as('vendor', self::SHOP));
        self::assertSame([], $list['items']);
        [, $all] = $this->call('GET', '/api/v1/products?active=false', null, $this->as('vendor', self::SHOP));
        self::assertCount(1, $all['items']);
    }

    public function testASaleOnTheWholeShopOrOneCategory(): void
    {
        $this->create($this->wax('A1', 'Un'));
        $this->create($this->wax('A2', 'Deux'));
        [$status, $result] = $this->call('PUT', '/api/v1/products/discounts', ['all' => true, 'discount' => ['percent' => 20, 'label' => 'Soldes']], $this->as('owner', self::SHOP));
        self::assertSame([200, 2], [$status, $result['updated']]);
        [, $list] = $this->call('GET', '/api/v1/products', null, $this->as('vendor', self::SHOP));
        self::assertSame(20, $list['items'][0]['discount']['percent']);
        [$status, $error] = $this->call('PUT', '/api/v1/products/discounts', ['discount' => ['percent' => 20]], $this->as('owner', self::SHOP));
        self::assertSame([422, 'NOTHING_SELECTED'], [$status, $error['code']]);
        [, $ended] = $this->call('PUT', '/api/v1/products/discounts', ['all' => true, 'discount' => null], $this->as('owner', self::SHOP));
        self::assertSame(2, $ended['updated']);
    }

    public function testCategoriesAreTwoLevelsAndUniqueByName(): void
    {
        [$status, $parent] = $this->call('POST', '/api/v1/categories', ['name' => 'Tissus'], $this->as('owner', self::SHOP));
        self::assertSame(201, $status);
        [$status, $child] = $this->call('POST', '/api/v1/categories', ['name' => 'Wax', 'parent_id' => $parent['id']], $this->as('owner', self::SHOP));
        self::assertSame(201, $status);
        [$status] = $this->call('POST', '/api/v1/categories', ['name' => 'Fin', 'parent_id' => $child['id']], $this->as('owner', self::SHOP));
        self::assertSame(422, $status, 'no third level');
        [$status] = $this->call('POST', '/api/v1/categories', ['name' => 'tissus'], $this->as('owner', self::SHOP));
        self::assertSame(409, $status);

        [$status, $renamed] = $this->call('PATCH', '/api/v1/categories/'.$parent['id'], ['name' => 'Étoffes'], $this->as('owner', self::SHOP) + ['If-Match' => '"1"']);
        self::assertSame([200, 'Étoffes'], [$status, $renamed['name']]);
        [, $list] = $this->call('GET', '/api/v1/categories', null, $this->as('vendor', self::SHOP));
        self::assertCount(2, $list['items']);
        [$status] = $this->call('POST', '/api/v1/categories', ['name' => 'X'], $this->as('vendor', self::SHOP));
        self::assertSame(403, $status);
    }

    public function testProvidersAreForTheOwnerToWriteAndAnyMemberToRead(): void
    {
        [$status, $provider] = $this->call('POST', '/api/v1/providers', ['name' => 'Grossiste Adjamé', 'phone' => '+22507000000', 'lead_time_days' => 5], $this->as('owner', self::SHOP));
        self::assertSame([201, 5], [$status, $provider['lead_time_days']]);
        [$status] = $this->call('POST', '/api/v1/providers', ['name' => 'X'], $this->as('vendor', self::SHOP));
        self::assertSame(403, $status);
        [$status, $read] = $this->call('GET', '/api/v1/providers/'.$provider['id'], null, $this->as('vendor', self::SHOP));
        self::assertSame([200, 'Grossiste Adjamé'], [$status, $read['name']]);

        [$status] = $this->call('PATCH', '/api/v1/providers/'.$provider['id'], ['notes' => 'ok'], $this->as('owner', self::SHOP));
        self::assertSame(428, $status);
        [$status, $changed] = $this->call('PATCH', '/api/v1/providers/'.$provider['id'], ['active' => false, 'notes' => 'fermé'], $this->as('owner', self::SHOP) + ['If-Match' => '"1"']);
        self::assertSame([200, false], [$status, $changed['active']]);
        [$status] = $this->call('PATCH', '/api/v1/providers/'.$provider['id'], ['lead_time_days' => 999], $this->as('owner', self::SHOP) + ['If-Match' => '"2"']);
        self::assertSame(422, $status);
        [, $list] = $this->call('GET', '/api/v1/providers', null, $this->as('vendor', self::OTHER));
        self::assertSame([], $list['items']);
    }

    public function testAProductCanReferenceOnlyAnExistingCategoryAndProvider(): void
    {
        [$status] = $this->call('POST', '/api/v1/products', $this->wax() + ['category_id' => '0192e3a0-0000-7000-8000-0000000000ff'], $this->as('owner', self::SHOP));
        self::assertSame(404, $status);
        [, $provider] = $this->call('POST', '/api/v1/providers', ['name' => 'Fournisseur'], $this->as('owner', self::SHOP));
        $product = $this->create($this->wax() + ['provider_id' => $provider['id']]);
        [, $byProvider] = $this->call('GET', '/api/v1/products?provider_id='.$provider['id'], null, $this->as('owner', self::SHOP));
        self::assertSame([$product['id']], array_column($byProvider['items'], 'id'));
    }

    public function testTheShopOpeningCreatesOneCategoryPerProductTypeOnlyOnce(): void
    {
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $event = static fn (string $id): array => ['id' => $id, 'data' => ['shop_id' => self::SHOP, 'name' => 'Awa', 'currency' => 'XOF', 'product_types' => ['clothing', 'food'], 'languages' => ['fr']]];
        $handlers['account.shop.updated.v1']($event('s1'));
        $handlers['account.shop.updated.v1']($event('s2'));
        [, $list] = $this->call('GET', '/api/v1/categories', null, $this->as('vendor', self::SHOP));
        self::assertCount(2, $list['items']);
        self::assertContains('clothing', array_column($list['items'], 'product_type'));
    }
}
