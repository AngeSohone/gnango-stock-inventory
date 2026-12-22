<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Id\Ids;
use Gnango\Sales\Application\Expenses;
use Gnango\Sales\Domain\Expense;
use Gnango\Sales\Domain\ExpenseCategory;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The shop's charges (rent, salaries...): the owner only. */
#[AsController]
#[Route('/api/v1/expenses')]
final readonly class ExpenseController
{
    public function __construct(private GatewayActorResolver $actors, private Expenses $expenses)
    {
    }

    #[Route('', methods: ['POST'])]
    public function record(Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        if (!is_int($body['amount'] ?? null)) {
            throw new InvalidValue('amount is a whole number in the smallest unit of the shop currency', 'amount');
        }
        $label = $body['label'] ?? '';
        if (!is_string($label)) {
            throw new InvalidValue('label must be text', 'label');
        }
        $expense = $this->expenses->record(
            $this->actors->resolve($request),
            Dates::day(JsonBody::string($body, 'spent_on', 10), 'spent_on'),
            ExpenseCategory::parse(JsonBody::string($body, 'category', 20)),
            $label,
            $body['amount'],
        );

        return new JsonResponse($expense->toArray(), 201);
    }

    /** The charges of a period (default: the last 30 days), both days included. */
    #[Route('', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $to = Dates::optional($request->query->getString('end'), 'end') ?? new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $from = Dates::optional($request->query->getString('start'), 'start') ?? $to->modify('-29 days');
        if ($from > $to) {
            throw new InvalidValue('start is after end', 'start');
        }
        $items = $this->expenses->list($this->actors->resolve($request), $from, $to);

        return new JsonResponse(['items' => array_map(static fn (Expense $e): array => $e->toArray(), $items)]);
    }

    #[Route('/{id}', methods: ['DELETE'])]
    public function delete(string $id, Request $request): Response
    {
        $this->expenses->delete($this->actors->resolve($request), Ids::isValid($id) ? $id : throw new InvalidValue('id must be a UUID', 'id'));

        return new Response('', 204);
    }
}
