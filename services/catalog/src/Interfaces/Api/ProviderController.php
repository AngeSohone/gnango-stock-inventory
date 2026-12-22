<?php

declare(strict_types=1);

namespace Gnango\Catalog\Interfaces\Api;

use Gnango\Catalog\Application\Providers;
use Gnango\Catalog\Domain\Provider;
use Gnango\Kernel\Http\Cursor;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Http\JsonBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/providers')]
final readonly class ProviderController
{
    private const FIELDS = ['name', 'contact_name', 'phone', 'email', 'address', 'payment_terms', 'notes', 'lead_time_days', 'active'];

    public function __construct(private GatewayActorResolver $actors, private Providers $providers)
    {
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $limit = max(1, min($request->query->getInt('limit', 50), 200));
        $q = $request->query->get('q');
        $q = is_string($q) && trim($q) !== '' ? trim($q) : null;
        $cursor = $request->query->get('cursor');
        $items = $this->providers->list($this->actors->resolve($request), $q, Cursor::decode(is_string($cursor) ? $cursor : null), $limit + 1);
        $more = count($items) > $limit;
        $items = array_slice($items, 0, $limit);
        $last = end($items);

        return new JsonResponse([
            'items' => array_map(static fn (Provider $p): array => $p->toArray(), $items),
            'next_cursor' => $more && $last !== false && $q === null ? Cursor::encode($last->id) : null,
        ]);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $provider = $this->providers->create($actor, JsonBody::string($body, 'name', 120), $this->fields($body, false));

        return new JsonResponse($provider->toArray(), 201, ['ETag' => IfMatch::etag($provider->version()), 'Location' => '/api/v1/providers/'.$provider->id]);
    }

    #[Route('/{id}', methods: ['GET'])]
    public function get(string $id, Request $request): JsonResponse
    {
        $provider = $this->providers->get($this->actors->resolve($request), $id);

        return new JsonResponse($provider->toArray(), 200, ['ETag' => IfMatch::etag($provider->version())]);
    }

    #[Route('/{id}', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $version = IfMatch::version($request);
        $provider = $this->providers->update($actor, $id, $version, $this->fields(JsonBody::read($request), true));

        return new JsonResponse($provider->toArray(), 200, ['ETag' => IfMatch::etag($provider->version())]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function fields(array $body, bool $withName): array
    {
        $out = [];
        foreach (self::FIELDS as $key) {
            if (($withName || $key !== 'name') && array_key_exists($key, $body)) {
                $out[$key] = $body[$key];
            }
        }

        return $out;
    }
}
