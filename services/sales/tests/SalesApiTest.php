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

    private function know(string $currency = 'XOF'): void
    {
        $handlers = $this->kernel->getContainer()->get(HandlerRegistry::class)->callables();
        $handlers['account.shop.created.v1']([
            'id' => 'evt-shop', 'type' => 'account.shop.created.v1', 'source' => 'account', 'shopid' => self::SHOP,
            'data' => ['shop_id' => self::SHOP, 'name' => 'Boutique Awa', 'currency' => $currency],
        ]);
        $handlers['catalog.product.created.v1']([
            'id' => 'evt-product', 'type' => 'catalog.product.created.v1', 'source' => 'catalog', 'shopid' => self::SHOP,
            'data' => ['product_id' => '0192e3a0-0000-7000-8000-0000000000d1', 'shop_id' => self::SHOP, 'name' => 'Wax', 'skus' => ['WAX-1', 'WAX-2'], 'variants' => [
                ['id' => self::V1, 'sku' => 'WAX-1', 'name' => 'Bleu', 'price' => ['amount' => 15000, 'currency' => $currency]],
                ['id' => self::V2, 'sku' => 'WAX-2', 'name' => null, 'price' => ['amount' => 500, 'currency' => $currency]],
            ]],
        ]);
    }

    /** @return array<string, mixed> */
    private function sale(string $method = 'cash', string $channel = 'store'): array
    {
        return [
            'channel' => $channel,
            'payment_method' => $method,
            'buyer' => ['name' => 'Awa Diop', 'phone' => '+221770000000'],
            'lines' => [['variant_id' => self::V1, 'quantity' => 2], ['variant_id' => self::V2, 'quantity' => 1]],
        ];
    }

    /** @return array<string, mixed> */
    private function checkout(string $url = '/api/v1/public/shops/'.self::SHOP.'/orders'): array
    {
        [$status, $order] = $this->call('POST', $url, [
            'buyer' => ['name' => 'Moussa', 'phone' => '+221771111111', 'email' => 'Moussa@Example.com'],
            'lines' => [['variant_id' => self::V1, 'quantity' => 1]],
            'delivery' => ['line' => 'Rue 12, Medina', 'city' => 'Dakar', 'country' => 'sn'],
        ]);
        self::assertSame(201, $status);

        return $order;
    }

    public function testASellerRecordsASalePaidAtOnceWithItsNumbersAndReceipt(): void
    {
        $this->know();
        [$status, $order] = $this->call('POST', '/api/v1/orders', $this->sale('mobile_money', 'instagram'), $this->as('vendor', self::SHOP));
        self::assertSame([201, 'paid', 'C-000001', date('Y').'-000001', 30500], [$status, $order['status'], $order['number'], $order['receipt_number'], $order['total']['amount']]);
        self::assertSame('sales.order.paid.v1', $this->events()->published()[1]->type());

        [, $second] = $this->call('POST', '/api/v1/orders', $this->sale(), $this->as('owner', self::SHOP));
        self::assertSame('C-000002', $second['number']);
        [$status, $receipt] = $this->call('GET', '/api/v1/orders/'.$order['id'].'/receipt', null, $this->as('vendor', self::SHOP));
        self::assertSame([200, 'Boutique Awa'], [$status, $receipt['shop']]);
    }

    public function testASaleInTheShopCannotBePaidOnline(): void
    {
        $this->know();
        [$status] = $this->call('POST', '/api/v1/orders', $this->sale('card'), $this->as('vendor', self::SHOP));
        self::assertSame(422, $status);
    }

    public function testTheOwnerSetsVatAndDeliveryAndTheCheckoutUsesThem(): void
    {
        $this->know();
        [$status] = $this->call('PUT', '/api/v1/settings', ['tax_rate' => 18, 'delivery_fee' => 1000, 'free_delivery_from' => 50000, 'paypal' => 'https://paypal.me/awa'], $this->as('vendor', self::SHOP));
        self::assertSame(403, $status, 'settings are the owner\'s');
        [$status, $settings] = $this->call('PUT', '/api/v1/settings', ['tax_rate' => 18, 'delivery_fee' => 1000, 'free_delivery_from' => 50000, 'paypal' => 'https://paypal.me/awa'], $this->as('owner', self::SHOP));
        self::assertSame([200, 18.0, 1000], [$status, (float) $settings['tax_rate'], $settings['delivery_fee']]);

        $order = $this->checkout();
        self::assertSame(['created', 16000, 1000, 'moussa@example.com'], [$order['status'], $order['total']['amount'], $order['delivery_fee']['amount'], $order['buyer']['email']]);
        self::assertSame((int) round(15000 * 18 / 118) + (int) round(1000 * 18 / 118), $order['tax']['amount']);
        self::assertSame('sales.order.created.v1', $this->events()->published()[0]->type());
    }

    public function testTheCustomerPaysByPayPalAndTheOwnerConfirms(): void
    {
        $this->know('EUR');
        $this->call('PUT', '/api/v1/settings', ['paypal' => 'https://paypal.me/awa', 'tax_rate' => 0], $this->as('owner', self::SHOP));
        $order = $this->checkout();

        [$status, $started] = $this->call('POST', '/api/v1/public/orders/'.$order['token'].'/payment', ['payment_method' => 'paypal']);
        self::assertSame([200, 'https://paypal.me/awa/150.00EUR', $order['number']], [$status, $started['instructions']['link'], $started['instructions']['reference']]);

        [$status] = $this->call('POST', '/api/v1/orders/'.$order['id'].'/payment-confirmation', null, $this->as('vendor', self::SHOP));
        self::assertSame(403, $status, 'only the owner confirms money');
        [$status, $paid] = $this->call('POST', '/api/v1/orders/'.$order['id'].'/payment-confirmation', null, $this->as('owner', self::SHOP));
        self::assertSame([200, 'paid', 'paypal'], [$status, $paid['status'], $paid['payment_method']]);
        [$status, $view] = $this->call('GET', '/api/v1/public/orders/'.$order['token']);
        self::assertSame([200, 'paid'], [$status, $view['status']]);
        [$status] = $this->call('GET', '/api/v1/public/orders/'.$order['token'].'/receipt');
        self::assertSame(200, $status);
    }

    public function testAMethodTheShopDoesNotOfferAndATransferWithoutAccountAreRefused(): void
    {
        $this->know();
        $order = $this->checkout();
        foreach (['paypal', 'bank_transfer'] as $method) {
            [$status, $error] = $this->call('POST', '/api/v1/public/orders/'.$order['token'].'/payment', ['payment_method' => $method]);
            self::assertSame([409, 'PAYMENT_UNAVAILABLE'], [$status, $error['code']]);
        }
        [$status] = $this->call('POST', '/api/v1/public/orders/'.$order['token'].'/payment', ['payment_method' => 'card']);
        self::assertSame(422, $status, 'online methods have their own path');
        [$status] = $this->call('POST', '/api/v1/orders/'.$order['id'].'/payment-confirmation', null, $this->as('owner', self::SHOP));
        self::assertSame(409, $status, 'nothing was chosen, nothing to confirm');
    }

    public function testBankTransferGivesAnEpcQrInEuros(): void
    {
        $this->know('EUR');
        $this->call('PUT', '/api/v1/settings', ['bank' => ['holder' => 'Awa SARL', 'account' => 'fr76 3000 6000 0112 3456 7890 189', 'bic' => 'AGRIFRPP']], $this->as('owner', self::SHOP));
        $order = $this->checkout();
        [, $started] = $this->call('POST', '/api/v1/public/orders/'.$order['token'].'/payment', ['payment_method' => 'bank_transfer']);
        self::assertStringStartsWith("BCD\n002\n1\nSCT\nAGRIFRPP\nAwa SARL\nFR7630006000011234567890189\nEUR150.00", $started['instructions']['qr']);
    }

    public function testShipThenRefundFollowTheLifecycle(): void
    {
        $this->know();
        $order = $this->checkout();
        $this->call('PUT', '/api/v1/settings', ['paypal' => 'a@b.co'], $this->as('owner', self::SHOP));
        $this->call('POST', '/api/v1/public/orders/'.$order['token'].'/payment', ['payment_method' => 'paypal']);
        [$status] = $this->call('POST', '/api/v1/orders/'.$order['id'].'/shipment', ['carrier' => 'DHL', 'tracking_code' => 'X1'], $this->as('vendor', self::SHOP));
        self::assertSame(409, $status, 'not paid yet');
        $this->call('POST', '/api/v1/orders/'.$order['id'].'/payment-confirmation', null, $this->as('owner', self::SHOP));

        [$status, $shipped] = $this->call('POST', '/api/v1/orders/'.$order['id'].'/shipment', ['carrier' => 'DHL', 'tracking_code' => 'X1', 'tracking_url' => 'https://dhl.example/X1'], $this->as('vendor', self::SHOP));
        self::assertSame([200, 'shipped', 'X1'], [$status, $shipped['status'], $shipped['tracking']['code']]);
        [$status] = $this->call('POST', '/api/v1/orders/'.$order['id'].'/refund', ['reason' => 'returned'], $this->as('vendor', self::SHOP));
        self::assertSame(403, $status, 'refunds are the owner\'s');
        [$status, $refunded] = $this->call('POST', '/api/v1/orders/'.$order['id'].'/refund', ['reason' => 'returned'], $this->as('owner', self::SHOP));
        self::assertSame([200, 'refunded'], [$status, $refunded['status']]);
        self::assertSame('sales.order.refunded.v1', $this->events()->published()[array_key_last($this->events()->published())]->type());

        [, $list] = $this->call('GET', '/api/v1/orders?status=refunded', null, $this->as('vendor', self::SHOP));
        self::assertCount(1, $list['items']);
        [$status] = $this->call('GET', '/api/v1/orders?status=pending', null, $this->as('vendor', self::SHOP));
        self::assertSame(422, $status);
    }

    public function testUnknownThingsAre404AndOtherShopsSeeNothing(): void
    {
        $this->know();
        $order = $this->checkout();
        [$status] = $this->call('GET', '/api/v1/orders/'.$order['id'], null, $this->as('owner', self::OTHER));
        self::assertSame(404, $status);
        [$status] = $this->call('GET', '/api/v1/public/orders/unknown-token');
        self::assertSame(404, $status);
        [$status] = $this->call('POST', '/api/v1/public/shops/'.self::OTHER.'/orders', ['buyer' => ['name' => 'x', 'phone' => '+221770000000'], 'lines' => [['variant_id' => self::V1, 'quantity' => 1]]]);
        self::assertSame(404, $status);
        [$status] = $this->call('GET', '/api/v1/orders', null, $this->as('admin'));
        self::assertSame(403, $status);
    }
}
