<?php

declare(strict_types=1);

namespace Gnango\Kernel\Http;

use Symfony\Component\HttpFoundation\JsonResponse;

final class HealthController
{
    public function __construct(private readonly string $service)
    {
    }

    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['status' => 'ok', 'service' => $this->service]);
    }
}
