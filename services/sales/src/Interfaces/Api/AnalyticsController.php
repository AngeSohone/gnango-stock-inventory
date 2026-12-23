<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Sales\Application\Analytics;
use Gnango\Sales\Application\Expenses;
use Gnango\Sales\Application\Reviews;
use Gnango\Sales\Domain\ExpenseCategory;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The shop's analysis (Business plan), its charges (owner), and the reviews customers left. */
#[AsController]
#[Route('/api/v1')]
final readonly class AnalyticsController
{
    private const ID = ['id' => '[0-9a-fA-F-]{36}'];
    private const CACHE = 'private, max-age=60';

    public function __construct(private GatewayActorResolver $actors, private Analytics $analytics, private Expenses $expenses, private Reviews $reviews, private Clock $clock)
    {
    }

    /** Default: the last 30 days. */
    #[Route('/analytics', methods: ['GET'])]
    public function overview(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $last = Params::queryDay($request, 'end') ?? $this->today();
        $first = Params::queryDay($request, 'start') ?? $last->modify('-29 days');
        $out = $this->analytics->overview($actor, $first, $last->modify('+1 day'));

        return new JsonResponse(['start' => Render::time($out['start']), 'end' => Render::time($out['end'])] + $out, 200, ['Cache-Control' => self::CACHE]);
    }

    #[Route('/analytics/monthly', methods: ['GET'])]
    public function monthly(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $months = $request->query->get('months', '12');
        if (preg_match('/^\d+$/', $months) !== 1 || (int) $months < 1 || (int) $months > 24) {
            throw new InvalidValue('months is a number from 1 to 24', 'months');
        }

        return new JsonResponse($this->analytics->monthly($actor, $this->clock->now(), (int) $months), 200, ['Cache-Control' => self::CACHE]);
    }

    /** Default: the last 365 days. */
    #[Route('/analytics/customers', methods: ['GET'])]
    public function customers(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $last = Params::queryDay($request, 'end') ?? $this->today();
        $first = Params::queryDay($request, 'start') ?? $last->modify('-364 days');
        $out = $this->analytics->zones($actor, $first, $last->modify('+1 day'));

        return new JsonResponse(['start' => Render::time($out['start']), 'end' => Render::time($out['end'])] + $out, 200, ['Cache-Control' => self::CACHE]);
    }

    #[Route('/expenses', methods: ['GET'])]
    public function listExpenses(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $today = $this->today();
        $first = Params::queryDay($request, 'start') ?? $today->modify('first day of this month')->modify('-365 days');
        $items = $this->expenses->list($actor, $first, (Params::queryDay($request, 'end') ?? $today)->modify('+1 day'));

        return new JsonResponse(array_map(Render::expense(...), $items), 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    #[Route('/expenses', methods: ['POST'])]
    public function record(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $category = ExpenseCategory::tryFrom(JsonBody::string($body, 'category', 20)) ?? throw new InvalidValue('unknown category', 'category');
        if (!is_int($body['amount_minor'] ?? null)) {
            throw new InvalidValue('amount_minor is a whole amount', 'amount_minor');
        }
        $e = $this->expenses->record($actor, Dates::day(JsonBody::string($body, 'spent_on', 10), 'spent_on'), $category, JsonBody::optionalString($body, 'label', 120) ?? '', $body['amount_minor']);

        return new JsonResponse(Render::expense($e), 201, ['Cache-Control' => Conditional::NO_STORE]);
    }

    #[Route('/expenses/{id}', requirements: self::ID, methods: ['DELETE'])]
    public function delete(string $id, Request $request): Response
    {
        $this->expenses->delete($this->actors->resolve($request), Params::uuid($id, 'id'));

        return new Response('', 204);
    }

    #[Route('/reviews', methods: ['GET'])]
    public function reviews(Request $request): JsonResponse
    {
        $found = $this->reviews->recent($this->actors->resolve($request), Params::queryUuid($request, 'product_id'));

        return new JsonResponse(array_map(static fn (array $x): array => Render::review($x[0]) + ['product_id' => $x[0]->productId, 'product_name' => $x[1], 'hidden' => $x[0]->hidden], $found), 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    #[Route('/reviews/{id}', requirements: self::ID, methods: ['PATCH'])]
    public function hide(string $id, Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        if (!is_bool($body['hidden'] ?? null)) {
            throw new InvalidValue('hidden is true or false', 'hidden');
        }
        $review = $this->reviews->hide($actor, Params::uuid($id, 'id'), $body['hidden']);

        return new JsonResponse(['id' => $review->id, 'hidden' => $review->hidden], 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    private function today(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->setTime(0, 0);
    }
}
