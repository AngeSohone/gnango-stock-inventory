<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Sales\Application\Analytics;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The shop's analysis. Periods are days, both included; the default is the last 30 days (a year for customers). */
#[AsController]
#[Route('/api/v1/analytics')]
final readonly class AnalyticsController
{
    public function __construct(private GatewayActorResolver $actors, private Analytics $analytics)
    {
    }

    #[Route('', methods: ['GET'])]
    public function overview(Request $request): JsonResponse
    {
        [$start, $end] = $this->period($request, 29);

        return $this->json($this->analytics->overview($this->actors->resolve($request), $start, $end));
    }

    #[Route('/monthly', methods: ['GET'])]
    public function monthly(Request $request): JsonResponse
    {
        return $this->json($this->analytics->monthly($this->actors->resolve($request), $request->query->getInt('months', 12)));
    }

    #[Route('/customers', methods: ['GET'])]
    public function customers(Request $request): JsonResponse
    {
        [$start, $end] = $this->period($request, 364);

        return $this->json($this->analytics->zones($this->actors->resolve($request), $start, $end));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data): JsonResponse
    {
        return new JsonResponse($data, 200, ['Cache-Control' => 'private, max-age=60']);
    }

    /** @return array{\DateTimeImmutable, \DateTimeImmutable} the first day, and the day after the last one */
    private function period(Request $request, int $defaultDays): array
    {
        $last = Dates::optional($request->query->getString('end'), 'end') ?? new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $first = Dates::optional($request->query->getString('start'), 'start') ?? $last->modify("-{$defaultDays} days");

        return [$first, $last->modify('+1 day')];
    }
}
