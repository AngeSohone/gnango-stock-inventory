<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure\Payments;

/** The SPI participant's notification (placeholder contract, see SpiGateway): its signature and its normalised form. */
final class SpiNotification
{
    public const SIGNATURE_HEADER = 'x-spi-signature';

    /** Placeholder scheme: hex HMAC-SHA256 of the raw body, keyed with the webhook secret. */
    public static function verify(string $payload, string $signature, string $secret): bool
    {
        return $secret !== '' && $signature !== '' && hash_equals(hash_hmac('sha256', $payload, $secret), strtolower(trim($signature)));
    }

    /**
     * `{provider_ref, reference, status: paid|failed, amount, currency, beneficiary, payer}`, or null when it is not a
     * final answer about a payment request.
     *
     * @param array<string, mixed> $body
     *
     * @return array{provider_ref: string, reference: string, status: string, amount: mixed, currency: string, beneficiary: mixed, payer: array<string, mixed>}|null
     */
    public static function parse(array $body): ?array
    {
        $status = ['paid' => 'paid', 'failed' => 'failed', 'expired' => 'failed', 'rejected' => 'failed'][strtolower((string) ($body['status'] ?? ''))] ?? null;
        if ($status === null || !is_string($body['id'] ?? null) || !is_string($body['reference'] ?? null)) {
            return null;
        }

        return [
            'provider_ref' => $body['id'],
            'reference' => $body['reference'],
            'status' => $status,
            'amount' => $body['amount'] ?? null,
            'currency' => strtoupper((string) ($body['currency'] ?? '')),
            'beneficiary' => $body['beneficiary'] ?? null,
            'payer' => is_array($body['payer'] ?? null) ? $body['payer'] : [],
        ];
    }
}
