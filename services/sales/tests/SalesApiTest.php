<?php

declare(strict_types=1);

namespace Gnango\Sales\Tests;

use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Tests\ApiTestCase;
use Gnango\Sales\Kernel;

final class SalesApiTest extends ApiTestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const OTHER = '0192e3a0-0000-7000-8000-0000000000a2';
    private const V1 = '0192e3a0-0000-7000-8000-0000000000b1';
    private const V2 = '0192e3a0-0000-7000-8000-0000000000b2';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    private function productCreated(): void
    {
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $handlers['catalog.product.created.v1']([
            'id' => 'evt-1', 'type' => 'catalog.product.created.v1', 'source' => 'catalog', 'shopid' => self::SHOP,
            'data' => ['product_id' => '0192e3a0-0000-7000-8000-0000000000d1', 'shop_id' => self::SHOP, 'name' => 'Wax', 'skus' => ['WAX-1', 'WAX-2'], 'variants' => [
                ['id' => self::V1, 'sku' => 'WAX-1', 'name' => 'Bleu', 'price' => ['amount' => 15000, 'currency' => 'XOF']],
                ['id' => self::V2, 'sku' => 'WAX-2', 'name' => null, 'price' => ['amount' => 500, 'currency' => 'XOF']],
            ]],
        ]);
    }

    /** @return array<string, mixed> */
    private function place(): array
    {
        [$status, $order] = $this->call('POST', '/api/v1/orders', ['lines' => [['variant_id' => self::V1, 'quantity' => 2], ['variant_id' => self::V2, 'quantity' => 1]]], $this->as('vendor', self::SHOP));
        self::assertSame(201, $status);

        return $order;
    }

    public function testAVendorSellsAtTheCatalogPricesAndPaymentEmitsTheEvent(): void
    {
        $this->productCreated();
        $order = $this->place();
        self::assertSame([30500, 'pending', 'Wax - Bleu'], [$order['total']['amount'], $order['status'], $order['lines'][0]['label']]);

        [$status, $paid] = $this->call('POST', '/api/v1/orders/'.$order['id'].'/payment', ['payment_method' => 'mobile_money'], $this->as('vendor', self::SHOP));
        self::assertSame([200, 'paid', 'mobile_money'], [$status, $paid['status'], $paid['payment_method']]);
        self::assertSame('sales.order.paid.v1', $this->events()->published()[0]->type());

        [$status, $again] = $this->call('POST', '/api/v1/orders/'.$order['id'].'/payment', ['payment_method' => 'cash'], $this->as('owner', self::SHOP));
        self::assertSame([409, 'INVALID_ORDER_STATE'], [$status, $again['error']['code'] ?? $again['code'] ?? null]);
        self::assertCount(1, $this->events()->published(), 'paid once, one event');
    }

    public function testCancelAndList(): void
    {
        $this->productCreated();
        $first = $this->place();
        $this->place();
        [$status, $cancelled] = $this->call('POST', '/api/v1/orders/'.$first['id'].'/cancellation', null, $this->as('owner', self::SHOP));
        self::assertSame([200, 'cancelled'], [$status, $cancelled['status']]);
        [, $list] = $this->call('GET', '/api/v1/orders', null, $this->as('vendor', self::SHOP));
        self::assertSame(['pending', 'cancelled'], array_column($list['items'], 'status'));
    }

    public function testUnknownVariantsAndOtherShopsAre404AndBadInputIs422(): void
    {
        $this->productCreated();
        [$status] = $this->call('POST', '/api/v1/orders', ['lines' => [['variant_id' => self::V1, 'quantity' => 1]]], $this->as('owner', self::OTHER));
        self::assertSame(404, $status);
        $order = $this->place();
        [$status] = $this->call('GET', '/api/v1/orders/'.$order['id'], null, $this->as('owner', self::OTHER));
        self::assertSame(404, $status);
        foreach ([['lines' => []], ['lines' => [['variant_id' => self::V1, 'quantity' => 0]]], ['lines' => [['variant_id' => 'x', 'quantity' => 1]]]] as $body) {
            [$status] = $this->call('POST', '/api/v1/orders', $body, $this->as('owner', self::SHOP));
            self::assertSame(422, $status);
        }
        [$status] = $this->call('POST', '/api/v1/orders/'.$order['id'].'/payment', ['payment_method' => 'bitcoin'], $this->as('owner', self::SHOP));
        self::assertSame(422, $status);
    }

    public function testAnAdminHasNoShopToSellIn(): void
    {
        [$status] = $this->call('GET', '/api/v1/orders', null, $this->as('admin'));
        self::assertSame(403, $status);
    }
}
