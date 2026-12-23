<?php

declare(strict_types=1);

namespace Gnango\Marketing\Infrastructure;

/** TikTok Shop open-platform signature. */
final class TikTokSigner
{
    /**
     * HMAC-SHA256 over secret + path + sorted query parameters (without `sign`, `access_token`) + JSON body + secret. A multipart
     * body is not signed.
     *
     * @param array<string, string> $params
     */
    public static function sign(string $secret, string $path, array $params, string $body = ''): string
    {
        ksort($params);
        $base = '';
        foreach ($params as $key => $value) {
            if ($key !== 'sign' && $key !== 'access_token') {
                $base .= $key.$value;
            }
        }

        return hash_hmac('sha256', $secret.$path.$base.$body.$secret, $secret);
    }
}
