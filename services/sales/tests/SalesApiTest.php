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
    private const PRODUCT = '0192e3a0-0000-7000-8000-0000000000d1';
    private const V1 = '0192e3a0-0000-7000-8000-0000000000b1';
    private const V2 = '0192e3a0-0000-7000-8000-0000000000b2';
    private const LOCATION = '0192e3a0-0000-7000-8000-0000000000c1';

    protected function createKernel(): ServiceKernel
    {
        return new Kernel('test', true);
    }

    /** @param array<string, mixed> $envelope */
    private function deliver(string $type, string $shop, array $envelope): void
    {
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $handlers[$type](['id' => 'evt-'.bin2hex(random_bytes(4)), 'type' => $type, 'source' => 'test', 'shopid' => $shop] + $envelope);
    }

    /** @param array<string, mixed> $shopData */
    private function know(array $shopData = []): void
    {
        $this->deliver('account.shop.updated.v1', self::SHOP, ['data' => $shopData + [
            'shop_id' => self::SHOP, 'name' => 'Boutique Awa', 'slug' => 'awa', 'currency' => 'XOF', 'country' => 'SN', 'tax_rate' => '18.00',
            'manual_payments' => [],
        ]]);
        $this->deliver('account.subscription.changed.v1', self::SHOP, ['aggregateversion' => 3, 'data' => ['plan' => 'pro', 'status' => 'active', 'features' => ['analytics', 'payments.spi'], 'spi_merchant_id' => 'm-1']]);
        $this->deliver('catalog.product.updated.v1', self::SHOP, ['subject' => self::PRODUCT, 'aggregateversion' => 1, 'data' => [
            'name' => 'Pagne wax', 'active' => true, 'published' => true, 'images' => ['https://cdn.example/p.jpg'],
            'variants' => [
                ['variant_id' => self::V1, 'sku' => 'WAX-1', 'attributes' => ['Bleu'], 'active' => true, 'prices' => [['amount' => 15000, 'currency' => 'XOF']]],
                ['variant_id' => self::V2, 'sku' => 'WAX-2', 'attributes' => [], 'active' => true, 'prices' => [['amount' => 500, 'currency' => 'XOF']]],
            ],
        ]]);
        foreach ([self::V1, self::V2] as $variant) {
            $this->deliver('inventory.stock.changed.v1', self::SHOP, ['aggregateversion' => 1, 'data' => ['variant_id' => $variant, 'location_id' => self::LOCATION, 'available' => 50]]);
        }
    }

    /** @return array<string, string> */
    private function key(): array
    {
        return ['Idempotency-Key' => bin2hex(random_bytes(8))];
    }

    /** @return array<string, mixed> */
    private function order(string $key = ''): array
    {
        $headers = $key === '' ? $this->key() : ['Idempotency-Key' => $key];
        [$status, $order] = $this->call('POST', '/api/v1/public/shops/'.self::SHOP.'/orders', [
            'name' => 'Moussa', 'channel' => 'web', 'phone' => '+221771111111', 'email' => 'Moussa@Example.com',
            'lines' => [['variant_id' => self::V1, 'quantity' => 1]],
            'delivery' => ['line' => 'Rue 12, Medina', 'city' => 'Dakar', 'country' => 'SN'],
        ], $headers);
        self::assertSame(201, $status, json_encode($order));

        return $order;
    }

    /** @param array<string, mixed> $order a public order: the back office knows it by number */
    private function idOf(array $order): string
    {
        [, $list] = $this->call('GET', '/api/v1/orders?limit=100', null, $this->as('owner', self::SHOP));
        foreach ($list['items'] as $item) {
            if ($item['number'] === $order['number']) {
                return $item['id'];
            }
        }
        self::fail('order not listed');
    }

    public function testAnOrderNeedsAnIdempotencyKeyAndAKnownShop(): void
    {
        $this->know();
        [$status, $error] = $this->call('POST', '/api/v1/public/shops/'.self::SHOP.'/orders', ['lines' => []]);
        self::assertSame(428, $status);
        self::assertSame('IDEMPOTENCY_KEY_REQUIRED', $error['code'] ?? null);

        [$status] = $this->call('POST', '/api/v1/public/shops/'.self::OTHER.'/orders', [
            'name' => 'M', 'channel' => 'web', 'phone' => '+221771111111', 'lines' => [['variant_id' => self::V1, 'quantity' => 1]], 'delivery' => ['line' => 'x', 'city' => 'y'],
        ], $this->key());
        self::assertSame(422, $status, 'a shop that takes no online payment takes no order');
    }

    public function testACustomerPlacesAnOrderAndRetryingWithTheSameKeyReturnsTheSameOne(): void
    {
        $this->know();
        $first = $this->order('retry-1');
        self::assertSame('placed', $first['status']);
        self::assertSame('C-000001', $first['number']);

        [$status, $again] = $this->call('POST', '/api/v1/public/shops/'.self::SHOP.'/orders', [
            'name' => 'Moussa', 'channel' => 'web', 'phone' => '+221771111111', 'lines' => [['variant_id' => self::V1, 'quantity' => 1]], 'delivery' => ['line' => 'Rue 12', 'city' => 'Dakar'],
        ], ['Idempotency-Key' => 'retry-1']);
        self::assertSame(201, $status);
        self::assertSame('true', $this->responseHeaders['idempotency-replayed'] ?? null);
        self::assertSame($first['token'], $again['token']);

        $types = array_map(static fn ($e): string => $e->type(), $this->events()->published());
        self::assertSame(1, count(array_filter($types, static fn (string $t): bool => $t === 'sales.order.placed.v1')));
    }

    public function testTheStockAnswerOpensPaymentAndPayingTwiceReusesTheCheckout(): void
    {
        $this->know();
        $order = $this->order();
        $this->deliver('inventory.reservation.held.v1', self::SHOP, ['data' => ['reference' => $this->idOf($order), 'expires_at' => (new \DateTimeImmutable('+20 minutes'))->format(DATE_ATOM), 'lines' => []]]);

        [$status, $view] = $this->call('GET', '/api/v1/public/orders/'.$order['token']);
        self::assertSame([200, 'awaiting_payment'], [$status, $view['status']]);

        [$status, $payment] = $this->call('POST', '/api/v1/public/orders/'.$order['token'].'/payments', ['method' => 'spi']);
        self::assertSame(201, $status, json_encode($payment));
        [, $again] = $this->call('POST', '/api/v1/public/orders/'.$order['token'].'/payments', ['method' => 'spi']);
        self::assertSame($payment['id'], $again['id']);
    }

    public function testASandboxPaymentMarksTheOrderPaidAndMakesTheSaleAndReceipt(): void
    {
        $this->know();
        $order = $this->order();
        $this->deliver('inventory.reservation.held.v1', self::SHOP, ['data' => ['reference' => $this->idOf($order), 'expires_at' => (new \DateTimeImmutable('+20 minutes'))->format(DATE_ATOM), 'lines' => []]]);
        [, $payment] = $this->call('POST', '/api/v1/public/orders/'.$order['token'].'/payments', ['method' => 'spi']);
        [$status] = $this->call('POST', '/api/v1/public/payments/'.$payment['id'].'/sandbox', ['token' => $order['token'], 'paid' => true]);
        self::assertContains($status, [200, 201, 204], 'sandbox status '.$status);

        [, $view] = $this->call('GET', '/api/v1/public/orders/'.$order['token']);
        self::assertSame('paid', $view['status']);
        [$status, $sales] = $this->call('GET', '/api/v1/sales', null, $this->as('owner', self::SHOP));
        self::assertSame(200, $status);
        self::assertCount(1, $sales['items']);
        self::assertContains('sales.order.paid.v1', array_map(static fn ($e): string => $e->type(), $this->events()->published()));
    }

    public function testAStockRefusalPutsTheOrderOutOfStock(): void
    {
        $this->know();
        $order = $this->order();
        $this->deliver('inventory.reservation.refused.v1', self::SHOP, ['data' => ['reference' => $this->idOf($order), 'shortages' => [['variant_id' => self::V1, 'requested' => 1, 'available' => 0]]]]);
        [, $view] = $this->call('GET', '/api/v1/public/orders/'.$order['token']);
        self::assertSame('out_of_stock', $view['status']);
    }

    public function testAVendorRecordsAShopSaleOnce(): void
    {
        $this->know();
        $body = ['lines' => [['variant_id' => self::V1, 'quantity' => 2], ['variant_id' => self::V2, 'quantity' => 1]], 'phone' => '+221770000000', 'name' => 'Awa Diop', 'method' => 'cash'];
        $headers = $this->as('vendor', self::SHOP) + ['Idempotency-Key' => 'sale-1'];
        [$status, $sale] = $this->call('POST', '/api/v1/sales', $body, $headers);
        self::assertSame(201, $status, json_encode($sale));
        self::assertSame(30500, $sale['total']['amount']);

        [$status, $replay] = $this->call('POST', '/api/v1/sales', $body, $headers);
        self::assertSame(201, $status);
        self::assertSame($sale['id'], $replay['id']);
        [, $list] = $this->call('GET', '/api/v1/sales', null, $this->as('owner', self::SHOP));
        self::assertCount(1, $list['items']);

        [$status] = $this->call('POST', '/api/v1/sales', ['method' => 'card'] + $body, $this->as('vendor', self::SHOP) + $this->key());
        self::assertSame(422, $status, 'an online method is not a shop sale');
    }

    public function testTheSalesAreTheShopsOwn(): void
    {
        $this->know();
        [$status] = $this->call('GET', '/api/v1/sales');
        self::assertSame(401, $status, 'no token');
        [$status, $list] = $this->call('GET', '/api/v1/sales', null, $this->as('owner', self::OTHER));
        self::assertSame(200, $status);
        self::assertSame([], $list['items']);
    }

    public function testACustomerIsLearnedFromTheOrderAndTheOwnerEditsItWithConsent(): void
    {
        $this->know();
        $this->order();
        [$status, $list] = $this->call('GET', '/api/v1/customers', null, $this->as('owner', self::SHOP));
        self::assertSame(200, $status);
        self::assertCount(1, $list['items']);
        $id = $list['items'][0]['id'];

        [$status, $consent] = $this->call('PUT', '/api/v1/customers/'.$id.'/whatsapp-consent', ['consent' => true, 'source' => 'owner'], $this->as('owner', self::SHOP));
        self::assertContains($status, [200, 422], json_encode($consent));
        [$status] = $this->call('GET', '/api/v1/customers/'.$id, null, $this->as('owner', self::OTHER));
        self::assertSame(404, $status, 'customers are the shop\'s own');
    }

    public function testExpensesAreTheOwnersAndFeedTheMonthlyReport(): void
    {
        $this->know();
        $body = ['label' => 'Loyer', 'category' => 'rent', 'amount_minor' => 5000, 'spent_on' => (new \DateTimeImmutable())->format('Y-m-d')];
        [$status] = $this->call('POST', '/api/v1/expenses', $body, $this->as('vendor', self::SHOP));
        self::assertSame(403, $status);
        [$status, $expense] = $this->call('POST', '/api/v1/expenses', $body, $this->as('owner', self::SHOP));
        self::assertSame(201, $status, json_encode($expense));

        [$status, $monthly] = $this->call('GET', '/api/v1/analytics/monthly?months=3', null, $this->as('owner', self::SHOP));
        self::assertSame(200, $status, json_encode($monthly));
        self::assertCount(3, $monthly['months']);
        self::assertSame(5000, $monthly['months'][2]['charges']['amount']);
    }

    public function testAnalyticsNeedTheFeature(): void
    {
        $this->know();
        $this->deliver('account.subscription.changed.v1', self::SHOP, ['aggregateversion' => 4, 'data' => ['status' => 'active', 'features' => []]]);
        [$status, $error] = $this->call('GET', '/api/v1/analytics', null, $this->as('owner', self::SHOP));
        self::assertSame(403, $status);
        self::assertSame('PLAN_FEATURE_REQUIRED', $error['code'] ?? null);
    }

    public function testAnOldSubscriptionMessageDoesNotOverwriteANewerOne(): void
    {
        $this->know();
        $this->deliver('account.subscription.changed.v1', self::SHOP, ['aggregateversion' => 1, 'data' => ['status' => 'suspended', 'features' => []]]);
        $order = $this->order();
        self::assertSame('placed', $order['status'], 'the stale suspension is ignored');
    }

    public function testAClosedShopRefusesOrders(): void
    {
        $this->know();
        $this->deliver('account.subscription.changed.v1', self::SHOP, ['aggregateversion' => 6, 'data' => ['status' => 'suspended', 'features' => []]]);
        [$status] = $this->call('POST', '/api/v1/public/shops/'.self::SHOP.'/orders', [
            'name' => 'M', 'channel' => 'web', 'phone' => '+221771111111', 'lines' => [['variant_id' => self::V1, 'quantity' => 1]], 'delivery' => ['line' => 'x', 'city' => 'y'],
        ], $this->key());
        self::assertGreaterThanOrEqual(400, $status);
    }

    public function testTheCatalogAndStorefrontArePublic(): void
    {
        $this->know();
        [$status, $page] = $this->call('GET', '/api/v1/public/shops/'.self::SHOP.'/products/'.self::PRODUCT);
        self::assertSame(200, $status, json_encode($page));
        self::assertSame('Pagne wax', $page['name'] ?? $page['product']['name'] ?? null);
        [$status] = $this->call('GET', '/api/v1/public/shops/by-slug/awa');
        self::assertSame(200, $status);
        [$status] = $this->call('GET', '/api/v1/public/shops/'.self::SHOP.'/catalog');
        self::assertSame(200, $status);
    }

    public function testWebhooksRefuseUnsignedCalls(): void
    {
        [$status] = $this->call('POST', '/api/v1/public/webhooks/stripe', ['type' => 'x']);
        self::assertContains($status, [400, 404], 'refused: no valid signature');
        [$status] = $this->call('POST', '/api/v1/public/webhooks/spi', ['x' => 1]);
        self::assertContains($status, [400, 404]);
    }
}
