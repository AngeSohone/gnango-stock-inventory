<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure\Payments;

/** `Stripe-Signature: t=<unix>,v1=<hmac>[,v1=...]`: HMAC-SHA256 of `<t>.<payload>`, recent enough. */
final class StripeSignature
{
    public static function verify(string $payload, string $header, string $secret, int $now, int $tolerance = 300): bool
    {
        $stamp = '';
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't') {
                $stamp = $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }
        if ($secret === '' || !ctype_digit($stamp) || $signatures === [] || abs($now - (int) $stamp) > $tolerance) {
            return false;
        }
        $expected = hash_hmac('sha256', $stamp.'.'.$payload, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    public static function sign(string $payload, string $secret, int $now): string
    {
        return 't='.$now.',v1='.hash_hmac('sha256', $now.'.'.$payload, $secret);
    }
}
