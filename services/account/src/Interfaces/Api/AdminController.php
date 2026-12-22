<?php

declare(strict_types=1);

namespace Gnango\Account\Interfaces\Api;

use Gnango\Account\Application\Platform;
use Gnango\Account\Domain\PaymentMethod;
use Gnango\Account\Domain\Plan;
use Gnango\Account\Domain\PlanSpec;
use Gnango\Account\Domain\SubscriptionPayment;
use Gnango\Account\Domain\SuspensionReason;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The platform's administrators: plans, suspension, payments received, earnings. */
#[AsController]
#[Route('/api/v1/admin')]
final readonly class AdminController
{
    public function __construct(private GatewayActorResolver $actors, private Platform $platform, private Clock $clock)
    {
    }

    #[Route('/plans', methods: ['GET'])]
    public function plans(Request $request): JsonResponse
    {
        return new JsonResponse(array_map(static fn (PlanSpec $s): array => $s->toArray(), $this->platform->plans($this->actors->resolve($request))));
    }

    /** Edits a plan: features, user and product limits, monthly prices. */
    #[Route('/plans/{plan}', methods: ['PUT'])]
    public function updatePlan(string $plan, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $prices = [];
        foreach (is_array($body['prices'] ?? []) ? ($body['prices'] ?? []) : throw new InvalidValue('prices is a list of {amount, currency}', 'prices') as $price) {
            if (!is_array($price) || !is_int($price['amount'] ?? null) || !is_string($price['currency'] ?? null)) {
                throw new InvalidValue('prices is a list of {amount, currency}', 'prices');
            }
            $prices[$price['currency']] = $price['amount'];
        }
        $spec = $this->platform->updatePlan(
            $this->actors->resolve($request),
            Plan::parse($plan),
            JsonBody::optionalStrings($body, 'features') ?? [],
            JsonBody::optionalInt($body, 'max_users'),
            JsonBody::optionalInt($body, 'max_products'),
            $prices,
        );

        return new JsonResponse($spec->toArray());
    }

    #[Route('/shops/{id}/suspension', methods: ['POST'])]
    public function suspend(string $id, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $shop = $this->platform->suspend($this->actors->resolve($request), $id, SuspensionReason::parse(JsonBody::string($body, 'reason', 20)), JsonBody::optionalString($body, 'note', 500));

        return new JsonResponse($shop->toArray($this->clock->now()));
    }

    /** Lifts the suspension (a period that ended still blocks the shop: record a payment). */
    #[Route('/shops/{id}/suspension', methods: ['DELETE'])]
    public function reinstate(string $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->platform->reinstate($this->actors->resolve($request), $id)->toArray($this->clock->now()));
    }

    #[Route('/shops/{id}/payments', methods: ['GET'])]
    public function payments(string $id, Request $request): JsonResponse
    {
        return new JsonResponse(array_map(static fn (SubscriptionPayment $p): array => $p->toArray(), $this->platform->paymentsOf($this->actors->resolve($request), $id)));
    }

    /** Records a payment received (cash, transfer, mobile money…): extends the plan and reopens the shop. */
    #[Route('/shops/{id}/payments', methods: ['POST'])]
    public function record(string $id, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $months = $body['months'] ?? null;
        if (!is_int($months)) {
            throw new InvalidValue('months is a whole number from 1 to 24', 'months');
        }
        $amount = $body['amount'] ?? null;
        if ($amount !== null && (!is_array($amount) || !is_int($amount['amount'] ?? null) || !is_string($amount['currency'] ?? null))) {
            throw new InvalidValue('amount is {amount, currency} in minor units', 'amount');
        }
        $shop = $this->platform->recordPayment(
            $this->actors->resolve($request),
            $id,
            Plan::parse(JsonBody::string($body, 'plan', 20)),
            $months,
            PaymentMethod::parse(JsonBody::string($body, 'method', 20)),
            $amount === null ? null : new Money($amount['amount'], Currency::tryFrom($amount['currency']) ?? throw new InvalidValue('currency must be XOF, EUR or USD', 'amount')),
            JsonBody::optionalString($body, 'reference', 120),
        );

        return new JsonResponse($shop->toArray($this->clock->now()), 201);
    }

    /**
     * What Gnango received from the shops, per country and currency, VAT split out: for tax filings. `start` and `end` are days
     * (end included; default: the current year). `format=csv` downloads every payment line.
     */
    #[Route('/earnings', methods: ['GET'])]
    public function earnings(Request $request): Response
    {
        $today = $this->clock->now()->setTime(0, 0);
        $start = $this->day((string) $request->query->get('start', ''), 'start') ?? $today->setDate((int) $today->format('Y'), 1, 1);
        $end = ($this->day((string) $request->query->get('end', ''), 'end') ?? $today)->modify('+1 day');
        $report = $this->platform->earnings($this->actors->resolve($request), $start, $end, (string) $request->query->get('country', ''));
        $report['end'] = $end->modify('-1 day')->format('Y-m-d');
        $report['start'] = $start->format('Y-m-d');
        if ($request->query->get('format', 'json') !== 'csv') {
            return new JsonResponse($report, 200, ['Cache-Control' => 'no-store']);
        }
        $out = fopen('php://temp', 'w+');
        \assert($out !== false);
        fputcsv($out, ['date', 'country', 'shop', 'plan', 'months', 'method', 'reference', 'currency', 'gross', 'vat', 'net'], escape: '');
        foreach ($report['lines'] as $line) {
            $exponent = Currency::from((string) $line['currency'])->exponent();
            $money = static fn (int $minor): string => $exponent === 0 ? (string) $minor : number_format($minor / 10 ** $exponent, $exponent, '.', '');
            fputcsv($out, [substr((string) $line['paid_at'], 0, 10), $line['country'], $line['shop_name'], $line['plan'], $line['months'], $line['method'], $line['reference'] ?? '', $line['currency'], $money((int) $line['gross']), $money((int) $line['vat']), $money((int) $line['net'])], escape: '');
        }
        rewind($out);

        return new Response((string) stream_get_contents($out), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="gnango-earnings-'.$report['start'].'-'.$report['end'].'.csv"', 'Cache-Control' => 'no-store']);
    }

    private function day(string $value, string $field): ?\DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        if ($day === false || $day->format('Y-m-d') !== $value) {
            throw new InvalidValue("{$field} is a day like 2026-12-31", $field);
        }

        return $day;
    }
}
