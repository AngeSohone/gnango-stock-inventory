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
        self::assertSame(['sales.customer.changed.v1', 'sales.order.created.v1', 'sales.order.paid.v1'], array_map(static fn ($e): string => $e->type(), $this->events()->published()));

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
        self::assertSame('sales.order.created.v1', $this->events()->published()[1]->type());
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

    public function testOrdersFeedTheCustomerBookByPhoneNumber(): void
    {
        $this->know();
        $this->call('POST', '/api/v1/orders', $this->sale('cash', 'instagram') + ['note' => 'x'], $this->as('vendor', self::SHOP));
        $body = $this->sale('cash', 'instagram');
        $body['buyer'] = ['name' => 'Awa', 'phone' => '+221 77 000 00 00', 'handle' => '@awa.d'];
        $this->call('POST', '/api/v1/orders', $body, $this->as('vendor', self::SHOP));
        $this->checkout();

        [$status, $list] = $this->call('GET', '/api/v1/customers', null, $this->as('vendor', self::SHOP));
        self::assertSame([200, 2], [$status, count($list['items'])]);
        [, $found] = $this->call('GET', '/api/v1/customers?q=awa', null, $this->as('owner', self::SHOP));
        self::assertCount(1, $found['items']);
        $awa = $found['items'][0];
        self::assertSame(['+221770000000', 2, 61000, 'awa.d'], [$awa['phone'], $awa['orders_count'], $awa['total_spent']['amount'], $awa['socials']['instagram']]);

        // the order of an unpaid checkout is linked but not counted yet
        [, $orders] = $this->call('GET', '/api/v1/orders?customer_id='.$awa['id'], null, $this->as('owner', self::SHOP));
        self::assertCount(2, $orders['items']);
        [, $moussa] = $this->call('GET', '/api/v1/customers?q=moussa', null, $this->as('owner', self::SHOP));
        self::assertSame([0, 'moussa@example.com'], [$moussa['items'][0]['orders_count'], $moussa['items'][0]['email']]);
    }

    public function testAnOwnerManagesCustomersWithAVersionCheckAndWhatsAppConsent(): void
    {
        $this->know();
        $owner = $this->as('owner', self::SHOP);
        [$status, $c] = $this->call('POST', '/api/v1/customers', ['phone' => '+221 78 111 11 11', 'name' => 'Fatou', 'socials' => ['whatsapp' => '@78111']], $owner);
        self::assertSame([201, '+221781111111', 1], [$status, $c['phone'], $c['version']]);
        [$status, $dup] = $this->call('POST', '/api/v1/customers', ['phone' => '+221781111111', 'name' => 'Other'], $owner);
        self::assertSame([409, 'PHONE_TAKEN'], [$status, $dup['code']]);
        [$status] = $this->call('POST', '/api/v1/customers', ['phone' => '781111111', 'name' => 'Other'], $owner);
        self::assertSame(422, $status);

        [$status, $updated] = $this->call('PUT', '/api/v1/customers/'.$c['id'], ['name' => 'Fatou S.', 'version' => 1, 'notes' => 'VIP'], $owner);
        self::assertSame([200, 'Fatou S.', 2], [$status, $updated['name'], $updated['version']]);
        [$status, $stale] = $this->call('PUT', '/api/v1/customers/'.$c['id'], ['name' => 'Again', 'version' => 1], $owner);
        self::assertSame([409, 'VERSION_CONFLICT'], [$status, $stale['code']]);

        [, $granted] = $this->call('PUT', '/api/v1/customers/'.$c['id'].'/whatsapp-consent', ['granted' => true], $owner);
        self::assertSame(['granted', 'shop'], [$granted['whatsapp_consent']['state'], $granted['whatsapp_consent']['source']]);
        [, $stopped] = $this->call('PUT', '/api/v1/customers/'.$c['id'].'/whatsapp-consent', ['granted' => false], $owner);
        self::assertSame('withdrawn', $stopped['whatsapp_consent']['state']);
        [$status, $refused] = $this->call('PUT', '/api/v1/customers/'.$c['id'].'/whatsapp-consent', ['granted' => true], $owner);
        self::assertSame([409, 'CONSENT_REFUSED'], [$status, $refused['code']]);

        // another shop never sees it
        [$status] = $this->call('GET', '/api/v1/customers/'.$c['id'], null, $this->as('owner', self::OTHER));
        self::assertSame(404, $status);
    }

    public function testACustomerReviewsWhatTheyPaidForAndTheOwnerCanHideIt(): void
    {
        $this->know();
        [, $paid] = $this->call('POST', '/api/v1/orders', $this->sale(), $this->as('vendor', self::SHOP));
        $order = $this->checkout();
        $product = '0192e3a0-0000-7000-8000-0000000000d1';
        $link = '/api/v1/public/orders/';

        // an unpaid order cannot be reviewed
        [$status] = $this->call('PUT', $link.$order['token'].'/reviews', ['product_id' => $product, 'rating' => 5]);
        self::assertSame(409, $status);

        [$status, $review] = $this->call('PUT', $link.$paid['token'].'/reviews', ['product_id' => $product, 'rating' => 4, 'comment' => 'Beau tissu']);
        self::assertSame([200, 'Awa D.', 4], [$status, $review['author'], $review['rating']]);
        [, $again] = $this->call('PUT', $link.$paid['token'].'/reviews', ['product_id' => $product, 'rating' => 5]);
        self::assertSame($review['id'], $again['id'], 'one review per order and product: it is rewritten');
        $this->call('PUT', $link.$paid['token'].'/reviews', ['rating' => 3, 'comment' => 'Livraison rapide']);
        [$status] = $this->call('PUT', $link.$paid['token'].'/reviews', ['product_id' => '0192e3a0-0000-7000-8000-0000000000ee', 'rating' => 3]);
        self::assertSame(404, $status);
        [$status] = $this->call('PUT', $link.$paid['token'].'/reviews', ['product_id' => $product, 'rating' => 9]);
        self::assertSame(422, $status);

        [, $mine] = $this->call('GET', $link.$paid['token'].'/reviews');
        self::assertCount(2, $mine['items']);
        [, $public] = $this->call('GET', '/api/v1/public/shops/'.self::SHOP.'/products/'.$product.'/reviews');
        self::assertSame([1, 5.0], [$public['count'], (float) $public['average']]);

        [$status] = $this->call('PATCH', '/api/v1/reviews/'.$review['id'], ['hidden' => true], $this->as('vendor', self::SHOP));
        self::assertSame(403, $status);
        [$status, $hidden] = $this->call('PATCH', '/api/v1/reviews/'.$review['id'], ['hidden' => true], $this->as('owner', self::SHOP));
        self::assertSame([200, true], [$status, $hidden['hidden']]);
        [, $public] = $this->call('GET', '/api/v1/public/shops/'.self::SHOP.'/products/'.$product.'/reviews');
        self::assertSame([0, null, []], [$public['count'], $public['average'], $public['items']]);
        [, $staff] = $this->call('GET', '/api/v1/reviews?product_id='.$product, null, $this->as('vendor', self::SHOP));
        self::assertCount(1, $staff['items']);
    }

    public function testTheOwnerKeepsTheChargesAndNobodyElseSeesThem(): void
    {
        $this->know();
        $owner = $this->as('owner', self::SHOP);
        $today = date('Y-m-d');
        [$status, $rent] = $this->call('POST', '/api/v1/expenses', ['spent_on' => $today, 'category' => 'rent', 'label' => ' Loyer ', 'amount' => 50000], $owner);
        self::assertSame([201, 'Loyer', 'rent', 50000, 'XOF'], [$status, $rent['label'], $rent['category'], $rent['amount']['amount'], $rent['amount']['currency']]);
        [, $other] = $this->call('POST', '/api/v1/expenses', ['spent_on' => '2020-01-15', 'category' => 'transport', 'amount' => 1000], $owner);
        self::assertSame('transport', $other['label'], 'no label: the category');

        [$status, $list] = $this->call('GET', '/api/v1/expenses', null, $owner);
        self::assertSame([200, 1], [$status, count($list['items'])]);
        [, $old] = $this->call('GET', '/api/v1/expenses?start=2020-01-01&end=2020-01-31', null, $owner);
        self::assertSame([$other['id']], array_column($old['items'], 'id'));

        foreach ([['POST', '/api/v1/expenses', ['spent_on' => $today, 'category' => 'rent', 'amount' => 1]], ['GET', '/api/v1/expenses', null], ['DELETE', '/api/v1/expenses/'.$rent['id'], null], ['GET', '/api/v1/analytics/monthly', null]] as [$method, $url, $body]) {
            [$status] = $this->call($method, $url, $body, $this->as('vendor', self::SHOP));
            self::assertSame(403, $status, "{$method} {$url}");
        }
        [$status] = $this->call('POST', '/api/v1/expenses', ['spent_on' => $today, 'category' => 'rent', 'amount' => 0], $owner);
        self::assertSame(422, $status);
        [$status] = $this->call('POST', '/api/v1/expenses', ['spent_on' => '2026-13-45', 'category' => 'rent', 'amount' => 5], $owner);
        self::assertSame(422, $status);
        [$status] = $this->call('POST', '/api/v1/expenses', ['spent_on' => $today, 'category' => 'fun', 'amount' => 5], $owner);
        self::assertSame(422, $status);

        [$status] = $this->call('DELETE', '/api/v1/expenses/'.$rent['id'], null, $this->as('owner', self::OTHER));
        self::assertSame(404, $status);
        [$status] = $this->call('DELETE', '/api/v1/expenses/'.$rent['id'], null, $owner);
        self::assertSame(204, $status);
    }

    public function testTheOverviewAddsUpPaidSalesByDayChannelAndProduct(): void
    {
        $this->know();
        $vendor = $this->as('vendor', self::SHOP);
        $this->call('POST', '/api/v1/orders', $this->sale('cash', 'instagram'), $vendor); // 30500
        $this->call('POST', '/api/v1/orders', $this->sale('mobile_money', 'instagram'), $vendor); // 30500
        $this->call('POST', '/api/v1/orders', ['channel' => 'store', 'payment_method' => 'cash', 'buyer' => ['name' => 'Ali', 'phone' => '+221772222222'], 'lines' => [['variant_id' => self::V2, 'quantity' => 4]]], $vendor); // 2000
        $this->checkout(); // not paid: not revenue

        [$status, $a] = $this->call('GET', '/api/v1/analytics', null, $vendor);
        self::assertSame([200, 63000, 3, 21000, 0], [$status, $a['revenue']['amount'], $a['orders'], $a['average_basket']['amount'], $a['previous_revenue']['amount']]);
        self::assertSame([['instagram', 2, 61000], ['store', 1, 2000]], array_map(static fn (array $c): array => [$c['channel'], $c['orders'], $c['revenue']['amount']], $a['channels']));
        self::assertSame([[date('Y-m-d'), 3, 63000]], array_map(static fn (array $d): array => [$d['day'], $d['orders'], $d['revenue']['amount']], $a['days']));
        self::assertSame(['Wax', 10, 63000], [$a['top'][0]['name'], $a['top'][0]['units'], $a['top'][0]['revenue']['amount']]);

        [$status] = $this->call('GET', '/api/v1/analytics?start=2026-12-31&end=2026-01-01', null, $vendor);
        self::assertSame(422, $status);
        [, $empty] = $this->call('GET', '/api/v1/analytics?start=2020-01-01&end=2020-01-31', null, $vendor);
        self::assertSame([0, 0], [$empty['orders'], $empty['revenue']['amount']]);
    }

    public function testTheMonthlyReportShowsChargesResultCartsAndAProjection(): void
    {
        $this->know();
        $owner = $this->as('owner', self::SHOP);
        $this->call('POST', '/api/v1/orders', $this->sale(), $owner); // 30500 paid
        $cart = $this->checkout(); // an online cart, still unpaid
        $this->call('POST', '/api/v1/expenses', ['spent_on' => date('Y-m-01'), 'category' => 'salaries', 'amount' => 10000], $owner);

        [$status, $report] = $this->call('GET', '/api/v1/analytics/monthly?months=3', null, $owner);
        self::assertSame([200, 3, 'XOF'], [$status, count($report['months']), $report['currency']]);
        $now = end($report['months']);
        self::assertSame(date('Y-m'), $now['month']);
        self::assertSame([30500, 1, 10000, 20500, 1, 0, 0], [$now['revenue']['amount'], $now['orders'], $now['charges']['amount'], $now['result']['amount'], $now['carts'], $now['carts_paid'], $now['carts_abandoned']]);
        self::assertSame(15000, $now['average_cart']['amount']);
        self::assertGreaterThanOrEqual(30500, $now['projected_revenue']['amount']);
        self::assertNull($report['months'][0]['projected_revenue']);
        self::assertSame([0, 0.0], [$report['months'][0]['revenue']['amount'], (float) $report['months'][0]['conversion']]);

        // the cart gets paid (PayPal, confirmed by the owner): conversion 1, and the zones know where Moussa lives
        $this->call('PUT', '/api/v1/settings', ['paypal' => 'https://paypal.me/awa', 'tax_rate' => 0], $owner);
        $this->call('POST', '/api/v1/public/orders/'.$cart['token'].'/payment', ['payment_method' => 'paypal']);
        $this->call('POST', '/api/v1/orders/'.$cart['id'].'/payment-confirmation', null, $owner);
        [, $report] = $this->call('GET', '/api/v1/analytics/monthly?months=1', null, $owner);
        self::assertSame([2, 1, 1.0, 45500], [$report['months'][0]['orders'], $report['months'][0]['carts_paid'], (float) $report['months'][0]['conversion'], $report['months'][0]['revenue']['amount']]);

        [, $zones] = $this->call('GET', '/api/v1/analytics/customers', null, $owner);
        self::assertSame(['Awa Diop', 'Moussa'], array_column($zones['top_customers'], 'name'));
        self::assertSame([['', '', 1, 1, 30500], ['SN', 'Dakar', 1, 1, 15000]], array_map(static fn (array $z): array => [$z['country'], $z['city'], $z['customers'], $z['orders'], $z['spent']['amount']], $zones['cities']));
        self::assertSame(['', 'SN'], array_column($zones['countries'], 'country'));
    }
}
