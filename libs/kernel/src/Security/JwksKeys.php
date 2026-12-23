<?php

declare(strict_types=1);

namespace Gnango\Kernel\Security;

use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use Gnango\Kernel\Error\UpstreamError;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Keycloak's signing keys (`…/protocol/openid-connect/certs`), cached 10 minutes and fetched again when a token names a
 * key the cache does not know (Keycloak rotated its keys).
 */
final class JwksKeys implements SigningKeys
{
    private const TTL = 600;

    /** @var array<string, Key>|null */
    private ?array $loaded = null;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly CacheItemPoolInterface $cache,
        private readonly string $url,
    ) {
    }

    public function keys(bool $refresh = false): array
    {
        if ($this->loaded !== null && !$refresh) {
            return $this->loaded;
        }
        $item = $this->cache->getItem('gnango.jwks.'.hash('sha256', $this->url));
        $set = $item->isHit() && !$refresh ? $item->get() : null;
        if (!is_array($set)) {
            try {
                $set = $this->http->request('GET', $this->url, ['timeout' => 5])->toArray();
            } catch (\Throwable $e) {
                throw new UpstreamError('the identity provider cannot be reached to check the token', 'IDP_UNAVAILABLE', 503);
            }
            $item->set($set)->expiresAfter(self::TTL);
            $this->cache->save($item);
        }

        return $this->loaded = JWK::parseKeySet($set, 'RS256');
    }
}
