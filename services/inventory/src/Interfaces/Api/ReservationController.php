<?php

declare(strict_types=1);

namespace Gnango\Inventory\Interfaces\Api;

use Gnango\Inventory\Application\Reservations;
use Gnango\Inventory\Domain\Reservation;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Http\JsonBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/reservations')]
final readonly class ReservationController
{
    private const ID = ['id' => '[0-9a-fA-F-]{36}'];

    public function __construct(private GatewayActorResolver $actors, private Reservations $reservations)
    {
    }

    #[Route('', methods: ['POST'])]
    public function reserve(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $minutes = $body['hold_minutes'] ?? 30;
        if (!is_int($minutes)) {
            throw new InvalidValue('hold_minutes must be a whole number', 'hold_minutes');
        }
        $reservation = $this->reservations->reserve($actor, JsonBody::string($body, 'reference', 100), Params::quantities($body), Params::optionalUuid($body['location_id'] ?? null, 'location_id'), $minutes);

        return $this->one($reservation, 201);
    }

    #[Route('/{id}', requirements: self::ID, methods: ['GET'])]
    public function get(string $id, Request $request): Response
    {
        $reservation = $this->reservations->get($this->actors->resolve($request), $id);

        return Conditional::json($request, $reservation->toArray(), Conditional::strong($reservation->version()), Conditional::NO_STORE);
    }

    #[Route('/{id}/confirm', requirements: self::ID, methods: ['POST'])]
    public function confirm(string $id, Request $request): JsonResponse
    {
        return $this->one($this->reservations->confirm($this->actors->resolve($request), $id));
    }

    #[Route('/{id}/release', requirements: self::ID, methods: ['POST'])]
    public function release(string $id, Request $request): JsonResponse
    {
        return $this->one($this->reservations->release($this->actors->resolve($request), $id));
    }

    private function one(Reservation $r, int $status = 200): JsonResponse
    {
        return new JsonResponse($r->toArray(), $status, ['ETag' => IfMatch::etag($r->version()), 'Cache-Control' => 'no-store']);
    }
}
