<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure\Payments;

use Gnango\Sales\Application\Payments\CheckoutSession;
use Gnango\Sales\Application\Payments\PaymentGateway;
use Gnango\Sales\Application\Payments\PayPalApi;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\PaymentProviderError;
use Gnango\Sales\Domain\PaymentUnavailable;
use Gnango\Sales\Domain\ShopProfile;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * PayPal for Partners: payments received on the shop's own PayPal business account. An order is created for that
 * merchant (`payee`, with the `PayPal-Auth-Assertion` header), the customer approves it on PayPal, a signed webhook
 * tells us, we capture it, and PayPal confirms the sale: never the browser. PayPal has no CFA franc: EUR and USD only.
 */
final readonly class PayPalGateway implements PaymentGateway, PayPalApi
{
    private const CURRENCIES = ['EUR', 'USD'];

    public function __construct(
        private HttpClientInterface $http,
        private string $clientId,
        private string $clientSecret,
        private string $webAppUrl,
        private string $webhookId = '',
        private string $apiUrl = 'https://api-m.paypal.com',
        private string $attributionId = '',
    ) {
    }

    public function available(PaymentMethod $method): bool
    {
        return $method === PaymentMethod::PAYPAL_CHECKOUT && $this->clientId !== '' && $this->clientSecret !== '';
    }

    public function start(Payment $payment, Order $order, ShopProfile $shop): CheckoutSession
    {
        $merchant = $shop->paypalMerchantId();
        $currency = $payment->amount->currency->value;
        if ($merchant === null || !in_array($currency, self::CURRENCIES, true)) {
            throw new PaymentUnavailable('PayPal is not available for this shop');
        }
        $page = rtrim($this->webAppUrl, '/').'/o/'.$order->token;
        [$status, $body] = $this->send('POST', '/v2/checkout/orders', $merchant, 'gnango-'.$payment->id, [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $payment->id,
                'custom_id' => $payment->shopId.':'.$payment->id,
                'description' => mb_substr($shop->name.' · '.$order->number, 0, 127),
                'amount' => ['currency_code' => $currency, 'value' => $payment->amount->decimal()],
                'payee' => ['merchant_id' => $merchant],
            ]],
            'payment_source' => ['paypal' => ['experience_context' => [
                'brand_name' => mb_substr($shop->name, 0, 127),
                'user_action' => 'PAY_NOW',
                'shipping_preference' => 'NO_SHIPPING',
                'return_url' => $page,
                'cancel_url' => $page,
            ]]],
        ]);
        $links = [];
        foreach (is_array($body['links'] ?? null) ? $body['links'] : [] as $link) {
            if (is_array($link) && is_string($link['rel'] ?? null) && is_string($link['href'] ?? null)) {
                $links[$link['rel']] = $link['href'];
            }
        }
        $url = $links['payer-action'] ?? $links['approve'] ?? null;
        if ($status >= 400 || !is_string($body['id'] ?? null) || $url === null) {
            throw new PaymentProviderError('PayPal refused this payment');
        }

        return new CheckoutSession($body['id'], $url);
    }

    public function capture(string $paypalOrderId, string $merchantId): array
    {
        [$status, $body] = $this->send('POST', '/v2/checkout/orders/'.rawurlencode($paypalOrderId).'/capture', $merchantId, 'gnango-capture-'.$paypalOrderId, null);

        return $status >= 400 ? [] : $body;
    }

    public function verifyWebhook(array $headers, array $event): bool
    {
        if ($this->webhookId === '') {
            return false;
        }
        [$status, $body] = $this->send('POST', '/v1/notifications/verify-webhook-signature', null, null, [
            'auth_algo' => $headers['paypal-auth-algo'] ?? '',
            'cert_url' => $headers['paypal-cert-url'] ?? '',
            'transmission_id' => $headers['paypal-transmission-id'] ?? '',
            'transmission_sig' => $headers['paypal-transmission-sig'] ?? '',
            'transmission_time' => $headers['paypal-transmission-time'] ?? '',
            'webhook_id' => $this->webhookId,
            'webhook_event' => $event,
        ]);

        return $status < 400 && ($body['verification_status'] ?? null) === 'SUCCESS';
    }

    /**
     * @param array<string, mixed>|null $json
     *
     * @return array{int, array<string, mixed>}
     */
    private function send(string $method, string $path, ?string $merchant, ?string $requestId, ?array $json): array
    {
        $unreachable = 'PayPal is unreachable: try again';
        [$status, $token] = Http::send($this->http, 'POST', rtrim($this->apiUrl, '/').'/v1/oauth2/token', [
            'auth_basic' => [$this->clientId, $this->clientSecret],
            'body' => ['grant_type' => 'client_credentials'],
        ], $unreachable);
        if ($status >= 400 || !is_string($token['access_token'] ?? null)) {
            throw new PaymentProviderError('PayPal refused the platform credentials');
        }
        $headers = ['Authorization' => 'Bearer '.$token['access_token']];
        if ($merchant !== null) {
            $headers['PayPal-Auth-Assertion'] = self::b64(['alg' => 'none']).'.'.self::b64(['iss' => $this->clientId, 'payer_id' => $merchant]).'.';
        }
        if ($this->attributionId !== '') {
            $headers['PayPal-Partner-Attribution-Id'] = $this->attributionId;
        }
        if ($requestId !== null) {
            $headers['PayPal-Request-Id'] = $requestId;
        }
        $options = ['headers' => $headers];
        if ($json !== null) {
            $options['json'] = $json;
        }

        return Http::send($this->http, $method, rtrim($this->apiUrl, '/').$path, $options, $unreachable);
    }

    /** @param array<string, string> $data */
    private static function b64(array $data): string
    {
        return rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }
}
