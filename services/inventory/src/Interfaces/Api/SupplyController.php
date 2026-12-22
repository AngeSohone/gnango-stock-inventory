<?php

declare(strict_types=1);

namespace Gnango\Inventory\Interfaces\Api;

use Gnango\Inventory\Application\Supplies;
use Gnango\Inventory\Domain\Supply;
use Gnango\Inventory\Domain\SupplyStatus;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Money\Currency;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[Route('/api/v1/supplies')]
final readonly class SupplyController
{
    private const ID = ['id' => '[0-9a-fA-F-]{36}'];

    public function __construct(private GatewayActorResolver $actors, private Supplies $supplies)
    {
    }

    #[Route('/monthly', methods: ['GET'])]
    public function monthly(Request $request): Response
    {
        $months = $request->query->getInt('months', 12);
        if ($months < 1 || $months > 36) {
            throw new InvalidValue('months is 1 to 36', 'months');
        }
        $actor = $this->actors->resolve($request);
        $rows = array_map(static fn (array $r): array => ['month' => $r['month'], 'supplies' => $r['supplies'], 'total' => $r['total']->toArray()], $this->supplies->monthlySpending($actor, $months));

        return Conditional::json($request, $rows, Conditional::weak([$actor->shop(), json_encode($rows, \JSON_THROW_ON_ERROR)]));
    }

    #[Route('', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        [$after, $limit] = Params::page($request);
        $status = $request->query->get('status');
        $enum = is_string($status) && $status !== '' ? (SupplyStatus::tryFrom($status) ?? throw new InvalidValue('unknown status', 'status')) : null;
        $items = $this->supplies->list($actor, $enum, Params::queryUuid($request, 'provider_id'), $after, $limit + 1);
        $body = Params::paged($items, $limit, static fn (Supply $s): array => $s->toArray(), static fn (Supply $s): string => $s->id);

        return Conditional::json($request, $body, Conditional::weak([$actor->shop(), ...array_map(static fn (Supply $s): string => $s->id.':'.$s->version(), $items)]));
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $currency = JsonBody::string($body, 'currency', 3);
        Currency::tryFrom($currency) ?? throw new InvalidValue('unsupported currency', 'currency');
        $supply = $this->supplies->create(
            $actor,
            Currency::from($currency),
            Params::supplyLines($body['lines'] ?? null, $currency),
            Params::optionalUuid($body['provider_id'] ?? null, 'provider_id'),
            Params::money($body['fees'] ?? null, $currency, 'fees'),
            Params::money($body['discount'] ?? null, $currency, 'discount'),
            JsonBody::optionalString($body, 'reference', 100),
            JsonBody::optionalString($body, 'notes', 1000),
        );

        return $this->one($supply, 201);
    }

    #[Route('/{id}', requirements: self::ID, methods: ['GET'])]
    public function get(string $id, Request $request): Response
    {
        $supply = $this->supplies->get($this->actors->resolve($request), $id);

        return Conditional::json($request, $supply->toArray(), Conditional::strong($supply->version()));
    }

    #[Route('/{id}', requirements: self::ID, methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $version = IfMatch::version($request);
        $body = JsonBody::read($request);
        $currency = $this->supplies->get($actor, $id)->currency->value;
        $supply = $this->supplies->update(
            $actor,
            $id,
            $version,
            array_key_exists('lines', $body) ? Params::supplyLines($body['lines'], $currency) : null,
            Params::money($body['fees'] ?? null, $currency, 'fees'),
            Params::money($body['discount'] ?? null, $currency, 'discount'),
            Params::optionalUuid($body['provider_id'] ?? null, 'provider_id'),
            JsonBody::optionalString($body, 'reference', 100),
            JsonBody::optionalString($body, 'notes', 1000),
        );

        return $this->one($supply);
    }

    #[Route('/{id}/order', requirements: self::ID, methods: ['POST'])]
    public function order(string $id, Request $request): JsonResponse
    {
        return $this->one($this->supplies->order($this->actors->resolve($request), $id, IfMatch::version($request)));
    }

    #[Route('/{id}/cancel', requirements: self::ID, methods: ['POST'])]
    public function cancel(string $id, Request $request): JsonResponse
    {
        return $this->one($this->supplies->cancel($this->actors->resolve($request), $id, IfMatch::version($request)));
    }

    #[Route('/{id}/receive', requirements: self::ID, methods: ['POST'])]
    public function receive(string $id, Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $key = Params::idempotencyKey($request);
        $body = $request->getContent() === '' ? [] : JsonBody::read($request);
        $quantities = null;
        if (is_array($body['lines'] ?? null)) {
            $quantities = [];
            foreach ($body['lines'] as $line) {
                if (!is_array($line) || !is_string($line['line_id'] ?? null) || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1) {
                    throw new InvalidValue('each line needs a line_id and a positive quantity', 'lines');
                }
                $quantities[$line['line_id']] = ($quantities[$line['line_id']] ?? 0) + $line['quantity'];
            }
        }
        $result = $this->supplies->receive($actor, $id, $key, Params::optionalUuid($body['location_id'] ?? null, 'location_id'), $quantities, Params::optionalVersion($request));
        $version = is_array($result['body']['supply'] ?? null) ? (int) ($result['body']['supply']['version'] ?? 1) : 1;

        return new JsonResponse($result['body'], 200, ['ETag' => IfMatch::etag($version), 'Cache-Control' => 'no-store'] + ($result['replayed'] ? ['Idempotent-Replayed' => 'true'] : []));
    }

    #[Route('/{id}/return', requirements: self::ID, methods: ['POST'])]
    public function return(string $id, Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $version = IfMatch::version($request);
        $body = JsonBody::read($request);
        $quantities = [];
        foreach (is_array($body['lines'] ?? null) ? $body['lines'] : [] as $line) {
            if (!is_array($line) || !is_string($line['line_id'] ?? null) || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1) {
                throw new InvalidValue('each line needs a line_id and a positive quantity', 'lines');
            }
            $quantities[$line['line_id']] = ($quantities[$line['line_id']] ?? 0) + $line['quantity'];
        }
        if ($quantities === []) {
            throw new InvalidValue('return at least one line', 'lines');
        }

        return $this->one($this->supplies->returnToProvider($actor, $id, $quantities, JsonBody::optionalString($body, 'reason', 500), $version));
    }

    private function one(Supply $supply, int $status = 200): JsonResponse
    {
        return new JsonResponse($supply->toArray(), $status, ['ETag' => IfMatch::etag($supply->version()), 'Cache-Control' => 'no-store'] + ($status === 201 ? ['Location' => '/api/v1/supplies/'.$supply->id] : []));
    }
}
