<?php

declare(strict_types=1);

namespace Gnango\Kernel\Security;

use Firebase\JWT\Key;

/** One RSA public key (`JWT_PUBLIC_KEY_PEM`): tests and local development without Keycloak only. */
final readonly class PemKey implements SigningKeys
{
    public function __construct(#[\SensitiveParameter] private string $pem)
    {
    }

    public function keys(bool $refresh = false): Key
    {
        return new Key($this->pem, 'RS256');
    }
}
