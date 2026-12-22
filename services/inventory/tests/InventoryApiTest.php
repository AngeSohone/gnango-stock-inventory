<?php

declare(strict_types=1);

namespace Gnango\Inventory\Tests;

use Gnango\Inventory\Application\ExpireReservations;
use Gnango\Inventory\Kernel;
use Gnango\Kernel\Http\ServiceKernel;
use Gnango\Kernel\Messaging\HandlerRegistry;
use Gnango\Kernel\Tests\ApiTestCase;

final class InventoryApiTest extends ApiTestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const OTHER = '0192e3a0-0000-7000-8000-0000000000a2';
    private const VARIANT = '0192e3a0-0000-7000-8000-0000000000b1';
    private const VARIANT2 = '0192e3a0-0000-7000-8000-0000000000b2';
    private const PRODUCT = '0192e3a0-0000-7000-8000-0000000000d1';
    private const CATEGORY = '0192e3a0-0000-7000-8000-0000000000f1';
    private const ORDER = '0192e3a0-0000-7000-8000-0000000000e1';

    private int $eventNumber = 0;

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    /** An event delivered the way the worker does (handler wrapped by the registry: one transaction, inbox check). */
    private function deliver(string $type, string $shop, array $data, ?string $id = null): void
    {
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $handlers[$type](['id' => $id ?? 'evt-'.++$this->eventNumber, 'type' => $type, 'source' => 'test', 'shopid' => $shop, 'data' => $data]);
    }

    private function shopOpened(string $shop = self::SHOP, string $currency = 'XOF'): void
    {
        $this->deliver('account.shop.created.v1', $shop, ['shop_id' => $shop, 'name' => 'Boutique', 'currency' => $currency]);
    }

    private function productCreated(string $shop = self::SHOP, int $min = 0): void
    {
        $this->deliver('catalog.product.created.v1', $shop, [
            'product_id' => self::PRODUCT, 'shop_id' => $shop, 'name' => 'Wax', 'category_id' => self::CATEGORY, 'active' => true,
            'variants' => [
                ['variant_id' => self::VARIANT, 'id' => self::VARIANT, 'sku' => 'WAX-1', 'attributes' => ['color' => 'Bleu'], 'title' => '', 'min_stock' => $min, 'active' => true],
                ['variant_id' => self::VARIANT2, 'id' => self::VARIANT2, 'sku' => 'WAX-2', 'attributes' => [], 'title' => 'Rouge', 'min_stock' => 0, 'active' => true],
            ],
        ]);
    }

    /** @return array<string, string> */
    private function owner(string $shop = self::SHOP, string $key = 'k'): array
    {
        return $this->as('owner', $shop) + ['Idempotency-Key' => $key];
    }

    /** @return array<string, mixed> */
    private function adjust(int $quantity, string $reason = 'adjustment', string $variant = self::VARIANT): array
    {
        return ['variant_id' => $variant, 'quantity' => $quantity, 'reason' => $reason];
    }

    private function stockUp(int $quantity, string $variant = self::VARIANT, string $key = 'up'): void
    {
        [$status] = $this->call('POST', '/api/v1/stock/adjustments', $this->adjust($quantity, 'adjustment', $variant), $this->owner(key: $key.$variant));
        self::assertSame(201, $status);
    }

    /** @return array<string, mixed> */
    private function newSupply(int $q1 = 10, int $c1 = 100, int $q2 = 10, int $c2 = 300, int $fees = 400): array
    {
        [$status, $supply] = $this->call('POST', '/api/v1/supplies', [
            'currency' => 'XOF', 'fees' => $fees, 'reference' => 'BL-1',
            'lines' => [['variant_id' => self::VARIANT, 'quantity' => $q1, 'unit_cost' => $c1], ['variant_id' => self::VARIANT2, 'quantity' => $q2, 'unit_cost' => $c2]],
        ], $this->as('vendor', self::SHOP));
        self::assertSame(201, $status, json_encode($supply));

        return $supply;
    }

    public function testTheOwnerAdjustsThenSeesTheLevelAndTheJournal(): void
    {
        $this->productCreated();
        [$status, $body] = $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(12), $this->owner());
        self::assertSame([201, 12, 'Wax - Bleu'], [$status, $body['item']['on_hand'], $body['item']['label']]);
        self::assertSame('inventory.stock.changed.v1', $this->events()->published()[0]->type());

        $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(-2, 'loss'), $this->owner(key: 'k2'));
        [, $list] = $this->call('GET', '/api/v1/stock', null, $this->as('vendor', self::SHOP));
        self::assertSame([1, 10, self::CATEGORY], [count($list['items']), $list['items'][0]['on_hand'], $list['items'][0]['category_id']]);
        [, $journal] = $this->call('GET', '/api/v1/stock/movements?variant_id='.self::VARIANT, null, $this->as('vendor', self::SHOP));
        self::assertSame([-2, 2], [$journal['items'][0]['quantity'], count($journal['items'])]);
        [, $legacy] = $this->call('GET', '/api/v1/stock/'.self::VARIANT.'/movements', null, $this->as('vendor', self::SHOP));
        self::assertCount(2, $legacy['items']);
    }

    public function testAnAdjustmentNeedsAnIdempotencyKeyAndReplaysTheFirstAnswer(): void
    {
        $this->productCreated();
        [$status, $error] = $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(5), $this->as('owner', self::SHOP));
        self::assertSame([422, 'IDEMPOTENCY_KEY_REQUIRED'], [$status, $error['error']['code'] ?? $error['code'] ?? null]);

        [, $first] = $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(5), $this->owner());
        [$status, $again] = $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(5), $this->owner());
        self::assertSame([201, $first['movement']['id']], [$status, $again['movement']['id']]);
        [, $list] = $this->call('GET', '/api/v1/stock', null, $this->as('vendor', self::SHOP));
        self::assertSame(5, $list['items'][0]['on_hand'], 'the replay moved nothing');
    }

    public function testRemovingMoreThanIsInStockIsRefusedWith422(): void
    {
        $this->productCreated();
        $this->stockUp(2);
        [$status, $error] = $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(-5), $this->owner(key: 'x'));
        self::assertSame([422, 'INSUFFICIENT_STOCK'], [$status, $error['error']['code'] ?? $error['code'] ?? null]);
    }

    public function testAVendorCannotAdjustAndBadInputIs422(): void
    {
        $this->productCreated();
        [$status] = $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(1), $this->as('vendor', self::SHOP) + ['Idempotency-Key' => 'v']);
        self::assertSame(403, $status);
        $n = 0;
        foreach ([['quantity' => 'x'] + $this->adjust(1), $this->adjust(1, 'sale'), $this->adjust(0), ['variant_id' => 'nope'] + $this->adjust(1)] as $body) {
            [$status] = $this->call('POST', '/api/v1/stock/adjustments', $body, $this->owner(key: 'b'.++$n));
            self::assertSame(422, $status);
        }
    }

    public function testLocationsStartWithTheShopAndTheOwnerAddsOthers(): void
    {
        [$status, $first] = $this->call('GET', '/api/v1/locations', null, $this->as('vendor', self::SHOP));
        self::assertSame([200, ['Boutique', true]], [$status, [$first[0]['name'], $first[0]['is_default']]]);
        [$status, $depot] = $this->call('POST', '/api/v1/locations', ['name' => 'Dépôt'], $this->as('owner', self::SHOP));
        self::assertSame([201, false], [$status, $depot['is_default']]);
        [$status] = $this->call('POST', '/api/v1/locations', ['name' => 'dépôt'], $this->as('owner', self::SHOP));
        self::assertSame(422, $status, 'same name');
        [$status] = $this->call('POST', '/api/v1/locations', ['name' => 'Annexe'], $this->as('vendor', self::SHOP));
        self::assertSame(403, $status);
        [, $all] = $this->call('GET', '/api/v1/locations', null, $this->as('owner', self::SHOP));
        self::assertSame(['Boutique', 'Dépôt'], array_column($all, 'name'));
    }

    public function testASupplyIsReceivedAtItsLandedCostAndOnlyOnce(): void
    {
        $this->shopOpened();
        $this->productCreated();
        $supply = $this->newSupply();
        self::assertSame([4400, 'draft'], [$supply['total']['amount'], $supply['status']]);
        $id = $supply['id'];
        $version = fn (int $v): array => ['If-Match' => '"'.$v.'"'] + $this->as('vendor', self::SHOP);
        [$status, $ordered] = $this->call('POST', "/api/v1/supplies/{$id}/order", null, $version(1));
        self::assertSame([200, 'ordered'], [$status, $ordered['status']]);

        $receive = ['Idempotency-Key' => 'r1'] + $this->as('vendor', self::SHOP);
        [$status] = $this->call('POST', "/api/v1/supplies/{$id}/receive", [], $this->as('vendor', self::SHOP));
        self::assertSame(422, $status, 'receiving needs an Idempotency-Key');
        [$status, $received] = $this->call('POST', "/api/v1/supplies/{$id}/receive", [], $receive);
        self::assertSame([200, 'received', 20], [$status, $received['supply']['status'], array_sum(array_column($received['stock'], 'on_hand'))]);
        [$status, $replay] = $this->call('POST', "/api/v1/supplies/{$id}/receive", [], $receive);
        self::assertSame([200, $received['stock'][0]['id']], [$status, $replay['stock'][0]['id']]);

        // fees are shared by value: 100 and 300 of 400 -> 110 and 330 per unit; vendors do not see costs, owners do
        [, $stock] = $this->call('GET', '/api/v1/stock', null, $this->as('owner', self::SHOP));
        $costs = array_column(array_map(static fn (array $i): array => ['v' => $i['variant_id'], 'c' => $i['avg_cost']['amount']], $stock['items']), 'c', 'v');
        self::assertSame([self::VARIANT => 110, self::VARIANT2 => 330], $costs);
        [, $seen] = $this->call('GET', '/api/v1/stock', null, $this->as('vendor', self::SHOP));
        self::assertNull($seen['items'][0]['avg_cost']);

        [$status] = $this->call('POST', "/api/v1/supplies/{$id}/receive", [], ['Idempotency-Key' => 'r2'] + $this->as('vendor', self::SHOP));
        self::assertSame(422, $status, 'nothing is left to receive');
        [, $monthly] = $this->call('GET', '/api/v1/supplies/monthly?months=3', null, $this->as('owner', self::SHOP));
        self::assertSame([1, 4400], [$monthly[0]['supplies'], $monthly[0]['total']['amount']]);
        [, $prov] = $this->call('GET', '/api/v1/stock/'.self::VARIANT.'/provenance', null, $this->as('owner', self::SHOP));
        self::assertSame([10, 1], [$prov[0]['quantity_received'], $prov[0]['receptions']]);
    }

    public function testAPartialReceptionThenAReturnToTheProvider(): void
    {
        $this->shopOpened();
        $this->productCreated();
        $supply = $this->newSupply(10, 100, 10, 100, 0);
        $id = $supply['id'];
        $line = $supply['lines'][0]['id'];
        $this->call('POST', "/api/v1/supplies/{$id}/order", null, ['If-Match' => '"1"'] + $this->as('vendor', self::SHOP));
        [, $part] = $this->call('POST', "/api/v1/supplies/{$id}/receive", ['lines' => [['line_id' => $line, 'quantity' => 4]]], ['Idempotency-Key' => 'p1'] + $this->as('vendor', self::SHOP));
        self::assertSame(['partially_received', 6], [$part['supply']['status'], $part['supply']['lines'][0]['remaining']]);

        [$status, $back] = $this->call('POST', "/api/v1/supplies/{$id}/return", ['lines' => [['line_id' => $line, 'quantity' => 1]], 'reason' => 'abîmé'], ['If-Match' => '"'.$part['supply']['version'].'"'] + $this->as('owner', self::SHOP));
        self::assertSame([200, 1], [$status, $back['lines'][0]['quantity_returned']]);
        [, $stock] = $this->call('GET', '/api/v1/stock/'.self::VARIANT, null, $this->as('owner', self::SHOP));
        self::assertSame(3, $stock['on_hand']);
        [$status] = $this->call('POST', "/api/v1/supplies/{$id}/return", ['lines' => [['line_id' => $line, 'quantity' => 1]]], ['If-Match' => '"'.$back['version'].'"'] + $this->as('vendor', self::SHOP));
        self::assertSame(403, $status, 'owner only');
    }

    public function testASupplyIsEditedWithItsVersionAndCancelled(): void
    {
        $this->shopOpened();
        $this->productCreated();
        $supply = $this->newSupply();
        [$status] = $this->call('PATCH', '/api/v1/supplies/'.$supply['id'], ['notes' => 'x'], $this->as('vendor', self::SHOP));
        self::assertSame(428, $status);
        [$status] = $this->call('PATCH', '/api/v1/supplies/'.$supply['id'], ['notes' => 'x'], ['If-Match' => '"9"'] + $this->as('vendor', self::SHOP));
        self::assertSame(409, $status);
        [$status, $edited] = $this->call('PATCH', '/api/v1/supplies/'.$supply['id'], ['notes' => 'x', 'fees' => 0], ['If-Match' => '"1"'] + $this->as('vendor', self::SHOP));
        self::assertSame([200, 4000, 2], [$status, $edited['total']['amount'], $edited['version']]);
        [, $cancelled] = $this->call('POST', '/api/v1/supplies/'.$supply['id'].'/cancel', null, ['If-Match' => '"2"'] + $this->as('vendor', self::SHOP));
        self::assertSame('cancelled', $cancelled['status']);
        [, $page] = $this->call('GET', '/api/v1/supplies?status=cancelled', null, $this->as('vendor', self::SHOP));
        self::assertSame([1, null], [count($page['items']), $page['next_cursor']]);
        [$status, $wrong] = $this->call('POST', '/api/v1/supplies', ['currency' => 'EUR', 'lines' => [['variant_id' => self::VARIANT, 'quantity' => 1, 'unit_cost' => 5]]], $this->as('vendor', self::SHOP));
        self::assertSame([422, 'SUPPLY_CURRENCY_MUST_BE_SHOP_CURRENCY'], [$status, $wrong['error']['code'] ?? $wrong['code'] ?? null]);
    }

    public function testAnOrderHoldsThenSellsItsUnitsAndARedeliveryChangesNothing(): void
    {
        $this->productCreated();
        $this->stockUp(10);
        $line = [['variant_id' => self::VARIANT, 'quantity' => 3, 'sku' => 'WAX-1']];
        $this->deliver('sales.order.placed.v1', self::SHOP, ['order_id' => self::ORDER, 'lines' => $line]);
        [, $stock] = $this->call('GET', '/api/v1/stock/'.self::VARIANT, null, $this->as('vendor', self::SHOP));
        self::assertSame([10, 7], [$stock['on_hand'], $stock['available']]);

        $this->deliver('sales.order.paid.v1', self::SHOP, ['order_id' => self::ORDER, 'lines' => $line], 'evt-paid');
        $this->deliver('sales.order.paid.v1', self::SHOP, ['order_id' => self::ORDER, 'lines' => $line], 'evt-paid');
        $this->deliver('sales.order.paid.v1', self::SHOP, ['order_id' => self::ORDER, 'lines' => $line], 'evt-paid-again'); // another message, same order
        [, $stock] = $this->call('GET', '/api/v1/stock/'.self::VARIANT, null, $this->as('vendor', self::SHOP));
        self::assertSame([7, 7], [$stock['on_hand'], $stock['available']]);
        [, $journal] = $this->call('GET', '/api/v1/stock/movements?variant_id='.self::VARIANT, null, $this->as('vendor', self::SHOP));
        self::assertSame(['sale', self::ORDER], [$journal['items'][0]['reason'], $journal['items'][0]['reference']]);
        self::assertCount(2, $journal['items']);
    }

    public function testAPaidOrderWithoutAHoldIsRecordedEvenBelowZeroAndARefundBringsItBack(): void
    {
        $this->productCreated();
        $this->stockUp(2);
        $line = [['variant_id' => self::VARIANT, 'quantity' => 3]];
        $this->deliver('sales.order.paid.v1', self::SHOP, ['order_id' => self::ORDER, 'lines' => $line]);
        [, $stock] = $this->call('GET', '/api/v1/stock/'.self::VARIANT, null, $this->as('vendor', self::SHOP));
        self::assertSame(-1, $stock['on_hand']);
        $this->deliver('sales.order.refunded.v1', self::SHOP, ['order_id' => self::ORDER, 'lines' => $line]);
        [, $stock] = $this->call('GET', '/api/v1/stock/'.self::VARIANT, null, $this->as('vendor', self::SHOP));
        self::assertSame(2, $stock['on_hand']);
    }

    public function testAnOrderWithoutEnoughStockIsRefusedAndNothingIsHeld(): void
    {
        $this->productCreated();
        $this->stockUp(2);
        $this->deliver('sales.order.placed.v1', self::SHOP, ['order_id' => self::ORDER, 'lines' => [['variant_id' => self::VARIANT, 'quantity' => 3]]]);
        $types = array_map(static fn ($e): string => $e->type(), $this->events()->published());
        self::assertContains('inventory.reservation.refused.v1', $types);
        [, $stock] = $this->call('GET', '/api/v1/stock/'.self::VARIANT, null, $this->as('vendor', self::SHOP));
        self::assertSame([2, 2], [$stock['on_hand'], $stock['available']]);
    }

    public function testACancelledOrderGivesItsUnitsBackAndAnExtendedHoldOutlivesTheWorker(): void
    {
        $this->productCreated();
        $this->stockUp(10);
        $line = [['variant_id' => self::VARIANT, 'quantity' => 4]];
        $this->deliver('sales.order.placed.v1', self::SHOP, ['order_id' => self::ORDER, 'lines' => $line]);
        $this->deliver('sales.order.cancelled.v1', self::SHOP, ['order_id' => self::ORDER]);
        [, $stock] = $this->call('GET', '/api/v1/stock/'.self::VARIANT, null, $this->as('vendor', self::SHOP));
        self::assertSame(10, $stock['available']);

        $other = '0192e3a0-0000-7000-8000-0000000000e2';
        $this->deliver('sales.order.placed.v1', self::SHOP, ['order_id' => $other, 'lines' => $line]);
        $this->deliver('sales.order.hold-extended.v1', self::SHOP, ['order_id' => $other, 'hold_until' => '2099-01-01T00:00:00+00:00']);
        ($this->kernel->getContainer()->get(ExpireReservations::class))();
        [, $stock] = $this->call('GET', '/api/v1/stock/'.self::VARIANT, null, $this->as('vendor', self::SHOP));
        self::assertSame(6, $stock['available']);
    }

    public function testReservationsHoldConfirmAndRelease(): void
    {
        $this->productCreated();
        $this->stockUp(5);
        $body = ['reference' => 'POS-1', 'lines' => [['variant_id' => self::VARIANT, 'quantity' => 3]], 'hold_minutes' => 10];
        [$status, $held] = $this->call('POST', '/api/v1/reservations', $body, $this->as('vendor', self::SHOP));
        self::assertSame([201, 'active'], [$status, $held['status']]);
        [, $again] = $this->call('POST', '/api/v1/reservations', $body, $this->as('vendor', self::SHOP));
        self::assertSame($held['id'], $again['id'], 'idempotent on the reference');
        [$status, $error] = $this->call('POST', '/api/v1/reservations', ['reference' => 'POS-2', 'lines' => [['variant_id' => self::VARIANT, 'quantity' => 3]]], $this->as('vendor', self::SHOP));
        self::assertSame([422, 'INSUFFICIENT_STOCK'], [$status, $error['error']['code'] ?? $error['code'] ?? null]);

        [, $confirmed] = $this->call('POST', '/api/v1/reservations/'.$held['id'].'/confirm', null, $this->as('vendor', self::SHOP));
        self::assertSame('confirmed', $confirmed['status']);
        [, $stock] = $this->call('GET', '/api/v1/stock/'.self::VARIANT, null, $this->as('vendor', self::SHOP));
        self::assertSame([2, 2], [$stock['on_hand'], $stock['available']]);
        [$status] = $this->call('POST', '/api/v1/reservations/'.$held['id'].'/release', null, $this->as('vendor', self::SHOP));
        self::assertSame(422, $status, 'already confirmed');

        self::assertSame(0, ($this->kernel->getContainer()->get(ExpireReservations::class))(), 'nothing is due yet (expiry itself is covered with a controlled clock in the PostgreSQL test)');
    }

    public function testTransfersMoveUnitsAtTheirCostBetweenLocations(): void
    {
        $this->productCreated();
        [, $first] = $this->call('GET', '/api/v1/locations', null, $this->as('owner', self::SHOP));
        [, $depot] = $this->call('POST', '/api/v1/locations', ['name' => 'Dépôt'], $this->as('owner', self::SHOP));
        $this->call('POST', '/api/v1/stock/adjustments', $this->adjust(8) + ['unit_cost' => ['amount' => 500, 'currency' => 'XOF']], $this->owner());
        $move = ['from_location_id' => $first[0]['id'], 'to_location_id' => $depot['id'], 'lines' => [['variant_id' => self::VARIANT, 'quantity' => 5]], 'note' => 'réassort'];
        [$status, $transfer] = $this->call('POST', '/api/v1/transfers', $move, $this->as('vendor', self::SHOP));
        self::assertSame([201, 5], [$status, $transfer['units']]);
        [, $stock] = $this->call('GET', '/api/v1/stock/'.self::VARIANT, null, $this->as('owner', self::SHOP));
        $by = array_column($stock['locations'], 'on_hand', 'location_id');
        self::assertSame([3, 5], [$by[$first[0]['id']], $by[$depot['id']]]);
        self::assertSame(500, $stock['locations'][0]['avg_cost']['amount']);
        [$status] = $this->call('POST', '/api/v1/transfers', ['lines' => [['variant_id' => self::VARIANT, 'quantity' => 9]]] + $move, $this->as('vendor', self::SHOP));
        self::assertSame(422, $status, 'not enough at the source');
        [$status] = $this->call('POST', '/api/v1/transfers', ['to_location_id' => $first[0]['id']] + $move, $this->as('vendor', self::SHOP));
        self::assertSame(422, $status, 'same location');
        [, $page] = $this->call('GET', '/api/v1/transfers', null, $this->as('vendor', self::SHOP));
        self::assertCount(1, $page['items']);
        [, $valuation] = $this->call('GET', '/api/v1/stock/valuation', null, $this->as('owner', self::SHOP));
        self::assertSame([8, 4000, 2], [$valuation['units'], $valuation['value']['amount'], count($valuation['by_location'])]);
    }

    public function testACountPostsItsDifferencesWhenTheOwnerValidates(): void
    {
        $this->productCreated();
        $this->stockUp(10);
        $this->stockUp(4, self::VARIANT2);
        [, $locations] = $this->call('GET', '/api/v1/locations', null, $this->as('vendor', self::SHOP));
        [$status, $count] = $this->call('POST', '/api/v1/stock-counts', ['location_id' => $locations[0]['id'], 'category_id' => self::CATEGORY, 'name' => 'Inventaire'], $this->as('vendor', self::SHOP));
        self::assertSame([201, 2, 'open'], [$status, $count['total_lines'], $count['status']]);
        $lines = ['lines' => [['variant_id' => self::VARIANT, 'counted' => 8], ['variant_id' => self::VARIANT2, 'counted' => 4]]];
        [$status, $entered] = $this->call('PUT', '/api/v1/stock-counts/'.$count['id'].'/lines', $lines, $this->as('vendor', self::SHOP));
        self::assertSame([200, 2, 1], [$status, $entered['counted_lines'], $entered['differences']]);
        [$status] = $this->call('POST', '/api/v1/stock-counts/'.$count['id'].'/validate', null, ['If-Match' => '"'.$entered['version'].'"'] + $this->as('vendor', self::SHOP));
        self::assertSame(403, $status, 'owner only');
        [$status] = $this->call('POST', '/api/v1/stock-counts/'.$count['id'].'/validate', null, $this->as('owner', self::SHOP));
        self::assertSame(428, $status);
        [$status, $done] = $this->call('POST', '/api/v1/stock-counts/'.$count['id'].'/validate', null, ['If-Match' => '"'.$entered['version'].'"'] + $this->as('owner', self::SHOP));
        self::assertSame([200, 'validated'], [$status, $done['status']]);
        [, $stock] = $this->call('GET', '/api/v1/stock/'.self::VARIANT, null, $this->as('vendor', self::SHOP));
        self::assertSame(8, $stock['on_hand']);
        [, $journal] = $this->call('GET', '/api/v1/stock/movements?variant_id='.self::VARIANT, null, $this->as('vendor', self::SHOP));
        self::assertSame(['count', -2], [$journal['items'][0]['reason'], $journal['items'][0]['quantity']]);
        [, $list] = $this->call('GET', '/api/v1/stock-counts?status=validated', null, $this->as('vendor', self::SHOP));
        self::assertSame([1, []], [count($list['items']), $list['items'][0]['lines']]);
        [$status] = $this->call('POST', '/api/v1/stock-counts/'.$count['id'].'/cancel', null, $this->as('vendor', self::SHOP));
        self::assertSame(422, $status, 'already validated');
    }

    public function testStockReadsByCategoryAvailabilityLowOnlyAndValuation(): void
    {
        $this->productCreated(min: 5);
        $this->stockUp(3);
        $this->stockUp(9, self::VARIANT2);
        [, $low] = $this->call('GET', '/api/v1/stock?low_only=true', null, $this->as('vendor', self::SHOP));
        self::assertSame([1, true], [count($low['items']), $low['items'][0]['low']]);
        [, $cats] = $this->call('GET', '/api/v1/stock/by-category', null, $this->as('vendor', self::SHOP));
        self::assertSame([self::CATEGORY, 2, 12], [$cats[0]['category_id'], $cats[0]['lines'], $cats[0]['on_hand']]);
        [$status, $availability] = $this->call('GET', '/api/v1/stock/availability?variant_id='.self::VARIANT.'&variant_id='.self::VARIANT2, null, $this->as('vendor', self::SHOP));
        self::assertSame([200, [3, 9]], [$status, array_column($availability, 'available')]);
        [$status] = $this->call('GET', '/api/v1/stock/availability', null, $this->as('vendor', self::SHOP));
        self::assertSame(422, $status);
        [, $page] = $this->call('GET', '/api/v1/stock?limit=1', null, $this->as('vendor', self::SHOP));
        [, $next] = $this->call('GET', '/api/v1/stock?limit=1&cursor='.$page['next_cursor'], null, $this->as('vendor', self::SHOP));
        self::assertNotSame($page['items'][0]['id'], $next['items'][0]['id']);
        [, $other] = $this->call('GET', '/api/v1/stock', null, $this->as('vendor', self::OTHER));
        self::assertSame([], $other['items'], 'another shop sees nothing');
    }

    public function testCatalogChangesRefreshTheLabelsMinimumAndArchiving(): void
    {
        $this->productCreated();
        $this->stockUp(3);
        $this->deliver('catalog.product.updated.v1', self::SHOP, [
            'product_id' => self::PRODUCT, 'shop_id' => self::SHOP, 'name' => 'Wax Premium', 'category_id' => null, 'active' => true,
            'variants' => [['variant_id' => self::VARIANT, 'id' => self::VARIANT, 'attributes' => ['color' => 'Bleu'], 'title' => '', 'min_stock' => 5, 'active' => true]],
        ]);
        [, $stock] = $this->call('GET', '/api/v1/stock', null, $this->as('vendor', self::SHOP));
        self::assertSame(['Wax Premium - Bleu', 5, true, null], [$stock['items'][0]['label'], $stock['items'][0]['min_level'], $stock['items'][0]['low'], $stock['items'][0]['category_id']]);
        self::assertContains('inventory.stock.low.v1', array_map(static fn ($e): string => $e->type(), $this->events()->published()));

        $this->deliver('catalog.product.archived.v1', self::SHOP, ['product_id' => self::PRODUCT, 'shop_id' => self::SHOP, 'variant_ids' => [self::VARIANT]]);
        $this->shopOpened();
        [$status, $error] = $this->call('POST', '/api/v1/supplies', ['currency' => 'XOF', 'lines' => [['variant_id' => self::VARIANT, 'quantity' => 1, 'unit_cost' => 5]]], $this->as('vendor', self::SHOP));
        self::assertSame([422, 'VARIANT_ARCHIVED'], [$status, $error['error']['code'] ?? $error['code'] ?? null]);
    }

    public function testOpeningStockFromCatalogBecomesMovementsOnceAndFillsTheCost(): void
    {
        $this->productCreated();
        $data = ['product_id' => self::PRODUCT, 'shop_id' => self::SHOP, 'lines' => [
            ['variant_id' => self::VARIANT, 'quantity' => 6, 'unit_cost' => ['amount' => 200, 'currency' => 'XOF']],
            ['variant_id' => self::VARIANT2, 'quantity' => null, 'unit_cost' => ['amount' => 90, 'currency' => 'XOF']],
        ]];
        $this->deliver('catalog.product.opening-stock.v1', self::SHOP, $data);
        $this->deliver('catalog.product.opening-stock.v1', self::SHOP, $data);
        [, $stock] = $this->call('GET', '/api/v1/stock', null, $this->as('owner', self::SHOP));
        $by = array_column($stock['items'], null, 'variant_id');
        self::assertSame([6, 200, 0, 90], [$by[self::VARIANT]['on_hand'], $by[self::VARIANT]['avg_cost']['amount'], $by[self::VARIANT2]['on_hand'], $by[self::VARIANT2]['avg_cost']['amount']]);
        [, $journal] = $this->call('GET', '/api/v1/stock/movements?variant_id='.self::VARIANT, null, $this->as('owner', self::SHOP));
        self::assertSame(['opening'], array_column($journal['items'], 'reason'));
    }
}
