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
 * BCEAO SPI (UEMOA instant payments) through a platform participant.
 *
 * !!! PLACEHOLDER CONTRACT !!! The participant's API is not public and differs from one participant to the next. This
 * class and `SpiNotification` are the only places that know the contract (the same plausible REST shape as the Python
 * version): when the participant's documentation is available, adapt `requestBody`, `parseCreated`, `SpiNotification::parse`
 * and the signature scheme. Addresses and secrets come from the environment (`SPI_*`).
 *
 * 1. `start` creates a payment request for the shop's beneficiary account; the participant answers with its id, a
 *    payment page and the payload a wallet scans as a QR code.
 * 2. The customer pays with their wallet. 3. The participant calls our webhook with a signed notification.
 */
final class SpiGateway implements PaymentGateway
{
    /** @var array{string, int}|null token and the time it expires */
    private ?array $token = null;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly Clock $clock,
        private readonly string $apiUrl,
        private readonly string $tokenUrl,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $participantCode,
        private readonly int $ttlSeconds = 1200,
    ) {
    }

    public function available(PaymentMethod $method): bool
    {
        return $method === PaymentMethod::SPI && $this->apiUrl !== '' && $this->tokenUrl !== '' && $this->clientId !== '' && $this->clientSecret !== '';
    }

    public function start(Payment $payment, Order $order, ShopProfile $shop): CheckoutSession
    {
        if ($shop->spiMerchantId === null) {
            throw new PaymentUnavailable("this shop's SPI account is not known yet");
        }
        [$status, $body] = Http::send($this->http, 'POST', rtrim($this->apiUrl, '/').'/payment-requests', [
            'json' => $this->requestBody($payment, $order, $shop, $shop->spiMerchantId),
            'headers' => ['Authorization' => 'Bearer '.$this->accessToken(), 'Idempotency-Key' => 'spi-'.$payment->id],
        ], 'the mobile payment service is unreachable: try again');
        $created = $status >= 400 ? null : self::parseCreated($body);

        return $created ?? throw new PaymentProviderError('the mobile payment service refused this payment');
    }

    /** The merchant reference sent to the participant: shop and payment ids, so a notification alone finds the payment. */
    public static function referenceOf(Payment $payment): string
    {
        return str_replace('-', '', $payment->shopId).str_replace('-', '', $payment->id);
    }

    /** @return array{string, string}|null shop id and payment id */
    public static function parseReference(string $reference): ?array
    {
        if (preg_match('/^[0-9a-f]{64}$/', $reference) !== 1) {
            return null;
        }
        $uuid = static fn (string $hex): string => substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);

        return [$uuid(substr($reference, 0, 32)), $uuid(substr($reference, 32))];
    }

    /** @return array<string, mixed> */
    private function requestBody(Payment $payment, Order $order, ShopProfile $shop, string $beneficiary): array
    {
        return [
            'participant_code' => $this->participantCode,
            'reference' => self::referenceOf($payment),
            'beneficiary' => $beneficiary,
            'amount' => $payment->amount->amount, // XOF has no minor unit
            'currency' => $payment->amount->currency->value,
            'description' => mb_substr($shop->name.' · '.$order->number, 0, 140),
            'expires_in' => $this->ttlSeconds,
        ];
    }

    /** @param array<string, mixed> $body */
    private static function parseCreated(array $body): ?CheckoutSession
    {
        if (!is_string($body['id'] ?? null) || !is_string($body['payment_url'] ?? null)) {
            return null;
        }

        return new CheckoutSession($body['id'], $body['payment_url'], is_string($body['qr_payload'] ?? null) && $body['qr_payload'] !== '' ? $body['qr_payload'] : null);
    }

    /** OAuth2 client credentials (placeholder), kept until it expires. */
    private function accessToken(): string
    {
        $now = $this->clock->now()->getTimestamp();
        if ($this->token !== null && $this->token[1] > $now + 30) {
            return $this->token[0];
        }
        [$status, $body] = Http::send($this->http, 'POST', $this->tokenUrl, [
            'body' => ['grant_type' => 'client_credentials', 'client_id' => $this->clientId, 'client_secret' => $this->clientSecret],
        ], 'the mobile payment service is unreachable: try again');
        if ($status >= 400 || !is_string($body['access_token'] ?? null)) {
            throw new PaymentProviderError('the mobile payment service is unreachable: try again');
        }
        $this->token = [$body['access_token'], $now + (int) (is_numeric($body['expires_in'] ?? null) ? $body['expires_in'] : 300)];

        return $this->token[0];
    }
}
