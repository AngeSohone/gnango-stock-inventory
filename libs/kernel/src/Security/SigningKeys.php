<?php

declare(strict_types=1);

namespace Gnango\Kernel\Security;

use Firebase\JWT\Key;

/** The public keys that may have signed an access token, by key id (`kid`). */
interface SigningKeys
{
    /** @return array<string, Key>|Key one key for every token (a PEM), or the set by kid (JWKS) */
    public function keys(bool $refresh = false): array|Key;
}
