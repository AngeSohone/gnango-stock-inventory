<?php

declare(strict_types=1);

namespace Gnango\Account\Interfaces\Api;

use Gnango\Account\Application\Integrations;
use Gnango\Account\Domain\IntegrationEnvironment;
use Gnango\Account\Domain\PlatformIntegration;
use Gnango\Account\Domain\Providers;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Http\JsonBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The credentials Gnango holds for payment and social-network APIs. Secrets are write-only: only a masked hint ever comes back. */
#[AsController]
#[Route('/api/v1/admin/integrations')]
final readonly class IntegrationsController
{
    public function __construct(private GatewayActorResolver $actors, private Integrations $integrations)
    {
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        return new JsonResponse(array_map([self::class, 'present'], $this->integrations->list($this->actors->resolve($request))), 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/{provider}', methods: ['GET'])]
    public function get(string $provider, Request $request): JsonResponse
    {
        return $this->one($this->integrations->get($this->actors->resolve($request), $provider));
    }

    /** `If-Match` is optional the first time; once configured it guards against two administrators overwriting each other. */
    #[Route('/{provider}', methods: ['PATCH'])]
    public function patch(string $provider, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $environment = JsonBody::optionalString($body, 'environment', 20);
        $enabled = $body['enabled'] ?? null;
        if ($enabled !== null && !is_bool($enabled)) {
            throw new InvalidValue('enabled must be true or false', 'enabled');
        }
        $integration = $this->integrations->configure(
            $this->actors->resolve($request),
            $provider,
            $request->headers->has('If-Match') ? IfMatch::version($request) : null,
            $environment === null ? null : (IntegrationEnvironment::tryFrom($environment) ?? throw new InvalidValue('environment is sandbox or production', 'environment')),
            $enabled,
            self::values($body, 'settings'),
            self::values($body, 'secrets'),
        );

        return $this->one($integration);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, ?string>
     */
    private static function values(array $body, string $key): array
    {
        $map = $body[$key] ?? [];
        if (!is_array($map)) {
            throw new InvalidValue("{$key} is an object of values", $key);
        }
        $values = [];
        foreach ($map as $name => $value) {
            if (!is_string($value) && $value !== null) {
                throw new InvalidValue("{$key}.{$name} is a string or null", (string) $name);
            }
            $values[(string) $name] = $value;
        }

        return $values;
    }

    private function one(PlatformIntegration $integration): JsonResponse
    {
        return new JsonResponse(self::present($integration), 200, ['Cache-Control' => 'no-store', 'ETag' => IfMatch::etag($integration->version())]);
    }

    /** @return array<string, mixed> */
    public static function present(PlatformIntegration $integration): array
    {
        $fields = [];
        foreach (Providers::fields($integration->provider) as $field) {
            $sealed = $field->secret ? ($integration->secrets()[$field->name] ?? null) : null;
            $value = $field->secret ? null : ($integration->settings()[$field->name] ?? null);
            $fields[] = ['name' => $field->name, 'secret' => $field->secret, 'required' => $field->required, 'pattern' => $field->pattern, 'value' => $value, 'is_set' => $field->secret ? $sealed !== null : $value !== null, 'hint' => $sealed?->hint];
        }
        $missing = $integration->missing();

        return [
            'provider' => $integration->provider->value,
            'kind' => $integration->provider->kind(),
            'markets' => $integration->provider->markets(),
            'environment' => $integration->environment()->value,
            'enabled' => $integration->enabled(),
            'configured' => $missing === [],
            'missing' => $missing,
            'fields' => $fields,
            'version' => $integration->version(),
            'updated_at' => $integration->updatedAt()?->format(\DATE_ATOM),
            'updated_by' => $integration->updatedBy(),
        ];
    }
}
