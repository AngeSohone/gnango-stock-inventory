<?php

declare(strict_types=1);

namespace Gnango\Inventory\Tests;

use Gnango\Inventory\Kernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Tests\ApiTestCase;

final class InventoryApiTest extends ApiTestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const OTHER = '0192e3a0-0000-7000-8000-0000000000a2';
    private const VARIANT = '0192e3a0-0000-7000-8000-0000000000b1';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    /** catalog's event, delivered the way the worker does (handler wrapped by the registry). */
    private function productCreated(string $shop = self::SHOP): void
    {
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $handlers['catalog.product.created.v1']([
            'id' => 'evt-'.$shop, 'type' => 'catalog.product.created.v1', 'source' => 'catalog', 'shopid' => $shop,
            'data' => ['product_id' => '0192e3a0-0000-7000-8000-0000000000d1', 'shop_id' => $shop, 'name' => 'Wax', 'skus' => ['WAX-1'],
                'variants' => [['id' => self::VARIANT, 'sku' => 'WAX-1', 'name' => 'Bleu']]],
        ]);
    }

    /** @return array<string, mixed> */
    private function adjust(int $quantity, string $reason = 'supply'): array
    {
        return ['variant_id' => self::VARIANT, 'quantity' => $quantity, 'reason' => $reason];
    }

    public function testTheOwnerReceivesGoodsThenSeesTheLevelAndTheJournal(): void
    {
        $this->productCreated();
        [$status, $body] = $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(12), $this->as('owner', self::SHOP));
        self::assertSame([201, 12, 'Wax - Bleu'], [$status, $body['item']['on_hand'], $body['item']['label']]);
        self::assertSame('inventory.stock.changed.v1', $this->events()->published()[0]->type());

        $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(-2, 'loss'), $this->as('owner', self::SHOP));
        [, $list] = $this->call('GET', '/api/v1/stock', null, $this->as('vendor', self::SHOP));
        self::assertSame([1, 10], [count($list['items']), $list['items'][0]['on_hand']]);
        [, $journal] = $this->call('GET', '/api/v1/stock/'.self::VARIANT.'/movements', null, $this->as('vendor', self::SHOP));
        self::assertSame([-2, 2], [$journal['items'][0]['quantity'], count($journal['items'])]);
    }

    public function testAPaidOrderEventDecrementsTheStockOnceEvenIfRedelivered(): void
    {
        $this->productCreated();
        $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(10), $this->as('owner', self::SHOP));
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $paid = ['id' => 'evt-paid-1', 'type' => 'sales.order.paid.v1', 'source' => 'sales', 'shopid' => self::SHOP, 'data' => [
            'order_id' => '0192e3a0-0000-7000-8000-0000000000e1', 'lines' => [['variant_id' => self::VARIANT, 'sku' => 'WAX-1', 'quantity' => 3]],
        ]];
        $handlers['sales.order.paid.v1']($paid);
        $handlers['sales.order.paid.v1']($paid); // redelivered: ignored by the inbox

        [, $list] = $this->call('GET', '/api/v1/stock', null, $this->as('vendor', self::SHOP));
        self::assertSame(7, $list['items'][0]['on_hand']);
        [, $journal] = $this->call('GET', '/api/v1/stock/'.self::VARIANT.'/movements', null, $this->as('vendor', self::SHOP));
        self::assertSame(['sale', '0192e3a0-0000-7000-8000-0000000000e1'], [$journal['items'][0]['reason'], $journal['items'][0]['reference']]);
    }

    public function testARefundedOrderBringsItsQuantitiesBackOnceAndCannotBeEnteredByHand(): void
    {
        $this->productCreated();
        $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(10), $this->as('owner', self::SHOP));
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $envelope = static fn (string $id, string $type): array => ['id' => $id, 'type' => $type, 'source' => 'sales', 'shopid' => self::SHOP, 'data' => [
            'order_id' => '0192e3a0-0000-7000-8000-0000000000e1', 'lines' => [['variant_id' => self::VARIANT, 'sku' => 'WAX-1', 'quantity' => 3]],
        ]];
        $handlers['sales.order.paid.v1']($envelope('evt-p', 'sales.order.paid.v1'));
        $handlers['sales.order.refunded.v1']($envelope('evt-r', 'sales.order.refunded.v1'));
        $handlers['sales.order.refunded.v1']($envelope('evt-r', 'sales.order.refunded.v1')); // redelivered

        [, $list] = $this->call('GET', '/api/v1/stock', null, $this->as('vendor', self::SHOP));
        self::assertSame(10, $list['items'][0]['on_hand']);
        [, $journal] = $this->call('GET', '/api/v1/stock/'.self::VARIANT.'/movements', null, $this->as('vendor', self::SHOP));
        self::assertSame(['return', 'sale', 'supply'], array_column($journal['items'], 'reason'));
        [$status] = $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(1, 'return'), $this->as('owner', self::SHOP));
        self::assertSame(422, $status);
    }

    public function testRemovingMoreThanIsInStockIsRefusedWith409(): void
    {
        $this->productCreated();
        $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(2), $this->as('owner', self::SHOP));
        [$status, $error] = $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(-5, 'adjustment'), $this->as('owner', self::SHOP));
        self::assertSame([409, 'INSUFFICIENT_STOCK'], [$status, $error['error']['code'] ?? $error['code'] ?? null]);
    }

    public function testAVendorCannotAdjustAndAnUnknownVariantIs404(): void
    {
        $this->productCreated();
        [$status] = $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(1), $this->as('vendor', self::SHOP));
        self::assertSame(403, $status);
        [$status] = $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(1), $this->as('owner', self::OTHER));
        self::assertSame(404, $status, 'another shop does not know this variant');
    }

    public function testBadInputIs422(): void
    {
        $this->productCreated();
        foreach ([['quantity' => 'x'] + $this->adjust(1), $this->adjust(1, 'sale'), $this->adjust(0), ['variant_id' => 'nope'] + $this->adjust(1)] as $body) {
            [$status] = $this->call('POST', '/api/v1/stock/adjustments', $body, $this->as('owner', self::SHOP));
            self::assertSame(422, $status);
        }
    }
}
