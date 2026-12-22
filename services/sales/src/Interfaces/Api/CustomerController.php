<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Id\Ids;
use Gnango\Sales\Application\Customers;
use Gnango\Sales\Domain\Customer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The shop's customer book. */
#[AsController]
#[Route('/api/v1/customers')]
final readonly class CustomerController
{
    public function __construct(private GatewayActorResolver $actors, private Customers $customers)
    {
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $c = $this->customers->create(
            $this->actors->resolve($request),
            JsonBody::string($body, 'phone', 30),
            JsonBody::string($body, 'name', 120),
            self::optional($body, 'email'),
            self::socials($body),
            self::optional($body, 'notes'),
        );

        return new JsonResponse($c->toArray(), 201, ['Location' => '/api/v1/customers/'.$c->id]);
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $items = $this->customers->list($this->actors->resolve($request), $request->query->getString('q') ?: null, $request->query->getInt('limit', 50));

        return new JsonResponse(['items' => array_map(static fn (Customer $c): array => $c->toArray(), $items)]);
    }

    #[Route('/{id}', methods: ['GET'])]
    public function get(string $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->customers->get($this->actors->resolve($request), $this->id($id))->toArray());
    }

    /** `version` is the one read: another change in between is refused (409 VERSION_CONFLICT). */
    #[Route('/{id}', methods: ['PUT'])]
    public function update(string $id, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        if (!is_int($body['version'] ?? null)) {
            throw new InvalidValue('version (the one you read) is required', 'version');
        }
        $c = $this->customers->update($this->actors->resolve($request), $this->id($id), $body['version'], JsonBody::string($body, 'name', 120), self::optional($body, 'email'), self::socials($body), self::optional($body, 'notes'));

        return new JsonResponse($c->toArray());
    }

    #[Route('/{id}/whatsapp-consent', methods: ['PUT'])]
    public function consent(string $id, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        if (!is_bool($body['granted'] ?? null)) {
            throw new InvalidValue('granted is true or false', 'granted');
        }

        return new JsonResponse($this->customers->setWhatsAppConsent($this->actors->resolve($request), $this->id($id), $body['granted'])->toArray());
    }

    /** @param array<string, mixed> $body */
    private static function optional(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;
        if ($value !== null && !is_string($value)) {
            throw new InvalidValue("{$key} must be text", $key);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, string|null>
     */
    private static function socials(array $body): array
    {
        $raw = $body['socials'] ?? [];
        if (!is_array($raw)) {
            throw new InvalidValue('socials is {facebook?, instagram?, whatsapp?, tiktok?}', 'socials');
        }
        $socials = [];
        foreach ($raw as $channel => $handle) {
            if (!is_string($channel) || ($handle !== null && !is_string($handle))) {
                throw new InvalidValue('socials is {facebook?, instagram?, whatsapp?, tiktok?}', 'socials');
            }
            $socials[$channel] = $handle;
        }

        return $socials;
    }

    private function id(string $id): string
    {
        return Ids::isValid($id) ? $id : throw new InvalidValue('id must be a UUID', 'id');
    }
}
