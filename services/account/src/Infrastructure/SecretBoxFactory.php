<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure;

use Gnango\Account\Application\SecretBox;

final class SecretBoxFactory
{
    /** @param string $keys comma-separated base64 keys, newest first; empty is refused in production */
    public static function create(string $keys, string $environment): SecretBox
    {
        $list = array_values(array_filter(array_map('trim', explode(',', $keys)), static fn (string $k): bool => $k !== ''));
        if ($list === []) {
            if ($environment === 'prod') {
                throw new \RuntimeException('INTEGRATIONS_ENCRYPTION_KEYS is required in production: 32 random bytes, base64-encoded (several, newest first, to rotate)');
            }
            $list = [SodiumSecretBox::DEV_KEY];
        }
        if ($environment === 'prod' && in_array(SodiumSecretBox::DEV_KEY, $list, true)) {
            throw new \RuntimeException('the development encryption key is refused in production');
        }

        return new SodiumSecretBox($list);
    }
}
