<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure\Payments;

use Gnango\Kernel\Clock\Clock;
use Gnango\Sales\Application\Payments\CheckoutSession;
use Gnango\Sales\Application\Payments\PaymentGateway;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\Payment;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\PaymentProviderError;
use Gnango\Sales\Domain\PaymentUnavailable;
use Gnango\Sales\Domain\ShopProfile;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Stripe Connect, direct charges: a Checkout Session is created on the shop's own connected account (`Stripe-Account`),
 * so the money goes to the shop and Gnango only holds the platform key. Checkout offers Apple Pay and Google Pay by itself.
 * The confirmation is the signed webhook, never the browser's return to the success page.
 */
final readonly class StripeGateway implements PaymentGateway
{
    public const LIFETIME_SECONDS = 1800; // Stripe's minimum

    public function __construct(
        private HttpClientInterface $http,
        private Clock $clock,
        private string $secretKey,
        private string $webAppUrl,
        private string $apiUrl = 'https://api.stripe.com',
    ) {
    }

    public function available(PaymentMethod $method): bool
    {
        return $method === PaymentMethod::CARD && $this->secretKey !== '';
    }

    public function start(Payment $payment, Order $order, ShopProfile $shop): CheckoutSession
    {
        if ($shop->stripeAccountId === null) {
            throw new PaymentUnavailable("this shop's Stripe account is not known yet");
        }
        $page = rtrim($this->webAppUrl, '/').'/o/'.$order->token;
        $form = [
            'mode' => 'payment',
            'phone_number_collection[enabled]' => 'true',
            'billing_address_collection' => 'auto',
            'success_url' => $page,
            'cancel_url' => $page,
            'client_reference_id' => $payment->id,
            'expires_at' => $this->clock->now()->getTimestamp() + self::LIFETIME_SECONDS,
            'line_items[0][quantity]' => 1,
            'line_items[0][price_data][currency]' => strtolower($payment->amount->currency->value),
            'line_items[0][price_data][unit_amount]' => $payment->amount->amount,
            'line_items[0][price_data][product_data][name]' => mb_substr($shop->name.' · '.$order->number, 0, 250),
        ];
        foreach (['payment_id' => $payment->id, 'shop_id' => $payment->shopId, 'order_id' => $order->id] as $key => $value) {
            $form["metadata[{$key}]"] = $value;
            $form["payment_intent_data[metadata][{$key}]"] = $value;
        }
        [$status, $body] = Http::send($this->http, 'POST', rtrim($this->apiUrl, '/').'/v1/checkout/sessions', [
            'body' => $form,
            'headers' => ['Authorization' => 'Bearer '.$this->secretKey, 'Stripe-Account' => $shop->stripeAccountId, 'Idempotency-Key' => 'checkout-'.$payment->id],
        ], 'the card payment service is unreachable: try again');
        if ($status >= 400 || !is_string($body['url'] ?? null) || !is_string($body['id'] ?? null)) {
            throw new PaymentProviderError('the card payment service refused this payment');
        }

        return new CheckoutSession($body['id'], $body['url']);
    }
}
