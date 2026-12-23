<?php

declare(strict_types=1);

namespace Gnango\Sales\Tests;

use Gnango\Kernel\Clock\FixedClock;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderLine;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\PaymentProviderError;
use Gnango\Sales\Domain\PaymentUnavailable;
use Gnango\Sales\Domain\ShopProfile;
use Gnango\Sales\Infrastructure\Payments\PayPalGateway;
use Gnango\Sales\Infrastructure\Payments\SpiGateway;
use Gnango\Sales\Infrastructure\Payments\SpiNotification;
use Gnango\Sales\Infrastructure\Payments\StripeGateway;
use Gnango\Sales\Infrastructure\Payments\StripeSignature;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The provider clients against simulated servers: what we send, what we do with the answers. Not checked against the real providers (no sandbox keys). */
final class PaymentGatewaysTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-05T10:00:00+00:00');
    }

    private function order(string $currency = 'XOF', int $price = 15000): Order
    {
        return Order::place(self::SHOP, 'C-000007', Channel::WEB, new Buyer('0192e3a0-0000-7000-8000-0000000000f1', 'Awa', '+221770000000'), [new OrderLine('0192e3a0-0000-7000-8000-0000000000b1', null, 'Wax', 1, Money::of($price, $currency))], Currency::from($currency), $this->now);
    }

    private function payment(Order $order, PaymentMethod $method): Payment
    {
        return Payment::online($order, $method, $this->now);
    }

    public function testStripeCreatesACheckoutOnTheShopsConnectedAccount(): void
    {
        $seen = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$seen): MockResponse {
            $seen = ['method' => $method, 'url' => $url, 'headers' => $options['normalized_headers'], 'body' => $options['body']];

            return new MockResponse(json_encode(['id' => 'cs_live_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_live_1']), ['http_code' => 200]);
        });
        $order = $this->order();
        $payment = $this->payment($order, PaymentMethod::CARD);
        $gateway = new StripeGateway($http, new FixedClock($this->now), 'sk_test_x', 'https://shop.example/');
        $shop = new ShopProfile(self::SHOP, 'Boutique', Currency::XOF, stripeAccountId: 'acct_shop');

        self::assertTrue($gateway->available(PaymentMethod::CARD));
        self::assertFalse($gateway->available(PaymentMethod::SPI));
        $checkout = $gateway->start($payment, $order, $shop);
        self::assertSame(['cs_live_1', 'https://checkout.stripe.com/c/pay/cs_live_1'], [$checkout->providerRef, $checkout->checkoutUrl]);
        self::assertSame(['POST', 'https://api.stripe.com/v1/checkout/sessions'], [$seen['method'], $seen['url']]);
        $headers = implode('|', $seen['headers']['authorization'] ?? []).'|'.implode('|', $seen['headers']['stripe-account'] ?? []).'|'.implode('|', $seen['headers']['idempotency-key'] ?? []);
        self::assertSame('Authorization: Bearer sk_test_x|Stripe-Account: acct_shop|Idempotency-Key: checkout-'.$payment->id, $headers);
        parse_str((string) $seen['body'], $form);
        self::assertSame(['payment', '15000', 'xof', (string) ($this->now->getTimestamp() + 1800), $payment->id, $payment->shopId], [
            $form['mode'], (string) $form['line_items'][0]['price_data']['unit_amount'], $form['line_items'][0]['price_data']['currency'], (string) $form['expires_at'], $form['client_reference_id'], $form['metadata']['shop_id'],
        ]);
        self::assertSame('https://shop.example/o/'.$order->token, $form['success_url']);
    }

    public function testStripeRefusalsAndOutagesBecomeProviderErrorsAndAShopWithoutAccountIsUnavailable(): void
    {
        $order = $this->order();
        $payment = $this->payment($order, PaymentMethod::CARD);
        $shop = new ShopProfile(self::SHOP, 'Boutique', Currency::XOF, stripeAccountId: 'acct_shop');
        $refused = new StripeGateway(new MockHttpClient(new MockResponse('{"error":{"message":"nope"}}', ['http_code' => 400])), new FixedClock($this->now), 'sk', 'https://x');
        $down = new StripeGateway(new MockHttpClient(new MockResponse('', ['error' => 'connection refused'])), new FixedClock($this->now), 'sk', 'https://x');
        foreach ([$refused, $down] as $gateway) {
            try {
                $gateway->start($payment, $order, $shop);
                self::fail('expected PaymentProviderError');
            } catch (PaymentProviderError) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(PaymentUnavailable::class);
        $refused->start($payment, $order, new ShopProfile(self::SHOP, 'Boutique', Currency::XOF));
    }

    public function testStripeWebhooksAreAuthenticatedByTheirSignatureAndItsAge(): void
    {
        $payload = '{"id":"evt_1"}';
        $now = 1_800_000_000;
        $header = StripeSignature::sign($payload, 'whsec', $now);
        self::assertTrue(StripeSignature::verify($payload, $header, 'whsec', $now + 60));
        self::assertTrue(StripeSignature::verify($payload, $header.',v1=00', 'whsec', $now), 'several signatures: one is enough');
        self::assertFalse(StripeSignature::verify($payload.' ', $header, 'whsec', $now), 'altered body');
        self::assertFalse(StripeSignature::verify($payload, $header, 'other', $now), 'wrong secret');
        self::assertFalse(StripeSignature::verify($payload, $header, 'whsec', $now + 301), 'too old');
        self::assertFalse(StripeSignature::verify($payload, $header, '', $now), 'no secret configured');
        self::assertFalse(StripeSignature::verify($payload, 'garbage', 'whsec', $now));
    }

    public function testPayPalCreatesAnOrderForTheMerchantAndCapturesItAndVerifiesWebhooksWithPayPal(): void
    {
        $calls = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $calls[] = [$method, $url, $options['body'] ?? '', $options['normalized_headers']];

            return match (true) {
                str_ends_with($url, '/v1/oauth2/token') => new MockResponse('{"access_token":"tok"}'),
                str_ends_with($url, '/v2/checkout/orders') => new MockResponse(json_encode(['id' => 'PPO-1', 'links' => [['rel' => 'self', 'href' => 'x'], ['rel' => 'payer-action', 'href' => 'https://paypal.example/approve']]])),
                str_ends_with($url, '/capture') => new MockResponse('{"status":"COMPLETED"}'),
                default => new MockResponse('{"verification_status":"SUCCESS"}'),
            };
        });
        $gateway = new PayPalGateway($http, 'cid', 'secret', 'https://shop.example', 'WH-1', 'https://paypal.test', 'BN-1');
        $order = $this->order('EUR', 1250);
        $payment = $this->payment($order, PaymentMethod::PAYPAL_CHECKOUT);
        $shop = new ShopProfile(self::SHOP, 'Boutique', Currency::EUR, manualPayments: ['paypal_merchant_id' => 'M123']);

        $checkout = $gateway->start($payment, $order, $shop);
        self::assertSame(['PPO-1', 'https://paypal.example/approve'], [$checkout->providerRef, $checkout->checkoutUrl]);
        $created = json_decode((string) $calls[1][2], true);
        self::assertSame(['12.50', 'EUR', 'M123', self::SHOP.':'.$payment->id], [
            $created['purchase_units'][0]['amount']['value'], $created['purchase_units'][0]['amount']['currency_code'], $created['purchase_units'][0]['payee']['merchant_id'], $created['purchase_units'][0]['custom_id'],
        ]);
        $assertion = implode('', $calls[1][3]['paypal-auth-assertion'] ?? []);
        self::assertStringStartsWith('PayPal-Auth-Assertion: eyJ', $assertion);
        self::assertSame(['iss' => 'cid', 'payer_id' => 'M123'], json_decode((string) base64_decode(explode('.', substr($assertion, strlen('PayPal-Auth-Assertion: ')))[1]), true));
        self::assertSame('BN-1', substr(implode('', $calls[1][3]['paypal-partner-attribution-id']), strlen('PayPal-Partner-Attribution-Id: ')));

        self::assertSame('COMPLETED', $gateway->capture('PPO-1', 'M123')['status']);
        self::assertTrue($gateway->verifyWebhook(['paypal-transmission-id' => 't'], ['event_type' => 'x']));
        self::assertFalse((new PayPalGateway($http, 'cid', 'secret', 'https://shop.example'))->verifyWebhook([], []), 'no webhook id configured');

        $this->expectException(PaymentUnavailable::class); // PayPal has no CFA franc
        $gateway->start($this->payment($this->order(), PaymentMethod::PAYPAL_CHECKOUT), $this->order(), new ShopProfile(self::SHOP, 'Boutique', Currency::XOF, manualPayments: ['paypal_merchant_id' => 'M123']));
    }

    public function testPayPalRefusingThePlatformCredentialsIsAProviderError(): void
    {
        $gateway = new PayPalGateway(new MockHttpClient(new MockResponse('{"error":"invalid_client"}', ['http_code' => 401])), 'cid', 'bad', 'https://shop.example');
        $order = $this->order('EUR', 1000);
        $this->expectException(PaymentProviderError::class);
        $gateway->start($this->payment($order, PaymentMethod::PAYPAL_CHECKOUT), $order, new ShopProfile(self::SHOP, 'B', Currency::EUR, manualPayments: ['paypal_merchant_id' => 'M1']));
    }

    public function testSpiCreatesAPaymentRequestWithItsTokenCachedAndItsReferenceFindsThePayment(): void
    {
        $tokenCalls = 0;
        $body = null;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$tokenCalls, &$body): MockResponse {
            if ($url === 'https://auth.spi.test/token') {
                ++$tokenCalls;

                return new MockResponse('{"access_token":"t","expires_in":300}');
            }
            $body = json_decode($options['body'], true);

            return new MockResponse('{"id":"req-9","payment_url":"https://pay.spi.test/req-9","qr_payload":"SPI|req-9"}');
        });
        $gateway = new SpiGateway($http, new FixedClock($this->now), 'https://api.spi.test', 'https://auth.spi.test/token', 'cid', 'secret', 'PART1');
        $order = $this->order();
        $payment = $this->payment($order, PaymentMethod::SPI);
        $shop = new ShopProfile(self::SHOP, 'Boutique', Currency::XOF, spiMerchantId: 'spi-shop');

        $checkout = $gateway->start($payment, $order, $shop);
        $gateway->start($payment, $order, $shop);
        self::assertSame(['req-9', 'SPI|req-9', 1], [$checkout->providerRef, $checkout->qrPayload, $tokenCalls], 'the token is reused until it expires');
        self::assertSame(['PART1', 'spi-shop', 15000, 'XOF'], [$body['participant_code'], $body['beneficiary'], $body['amount'], $body['currency']]);
        self::assertSame([self::SHOP, $payment->id], SpiGateway::parseReference(SpiGateway::referenceOf($payment)));
        self::assertNull(SpiGateway::parseReference('not-a-reference'));
    }

    public function testSpiNotificationsAreSignedAndNormalised(): void
    {
        $payload = '{"id":"req-9"}';
        $signature = hash_hmac('sha256', $payload, 's3cret');
        self::assertTrue(SpiNotification::verify($payload, strtoupper($signature), 's3cret'));
        self::assertFalse(SpiNotification::verify($payload, $signature, 'other'));
        self::assertFalse(SpiNotification::verify($payload, '', 's3cret'));
        self::assertFalse(SpiNotification::verify($payload, $signature, ''));
        self::assertSame('failed', SpiNotification::parse(['id' => 'r', 'reference' => 'x', 'status' => 'EXPIRED'])['status'] ?? null);
        self::assertNull(SpiNotification::parse(['id' => 'r', 'reference' => 'x', 'status' => 'pending']));
        self::assertNull(SpiNotification::parse(['status' => 'paid']));
    }

    public function testMoneyIsWrittenTheWayProvidersExpectIt(): void
    {
        self::assertSame(['15000', '12.50', '0.05', '100.00'], [Money::of(15000, 'XOF')->decimal(), Money::of(1250, 'EUR')->decimal(), Money::of(5, 'USD')->decimal(), Money::of(10000, 'EUR')->decimal()]);
    }
}
