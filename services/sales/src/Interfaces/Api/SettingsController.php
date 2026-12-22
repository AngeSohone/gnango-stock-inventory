<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Sales\Application\Settings;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/settings')]
final readonly class SettingsController
{
    public function __construct(private GatewayActorResolver $actors, private Settings $settings)
    {
    }

    #[Route('', methods: ['GET'])]
    public function get(Request $request): JsonResponse
    {
        return new JsonResponse($this->settings->get($this->actors->resolve($request))->toArray());
    }

    #[Route('', methods: ['PUT'])]
    public function update(Request $request): JsonResponse
    {
        $b = JsonBody::read($request);
        $int = static function (string $key) use ($b): ?int {
            $v = $b[$key] ?? null;
            if ($v !== null && !is_int($v)) {
                throw new InvalidValue("{$key} must be a whole number of the smallest currency unit", $key);
            }

            return $v;
        };
        $rate = $b['tax_rate'] ?? 0;
        if (!is_int($rate) && !is_float($rate)) {
            throw new InvalidValue('tax_rate is a percentage, like 18 or 19.6', 'tax_rate');
        }
        $bank = $b['bank'] ?? null;
        if ($bank !== null && !is_array($bank)) {
            throw new InvalidValue('bank is {holder, account, bic}', 'bank');
        }
        /** @var array{holder?: string, account?: string, bic?: string}|null $bank */
        $profile = $this->settings->update(
            $this->actors->resolve($request),
            (int) round($rate * 100),
            $int('delivery_fee') ?? 0,
            $int('free_delivery_from'),
            $int('express_fee'),
            isset($b['paypal']) && is_string($b['paypal']) ? $b['paypal'] : null,
            $bank,
        );

        return new JsonResponse($profile->toArray());
    }
}
