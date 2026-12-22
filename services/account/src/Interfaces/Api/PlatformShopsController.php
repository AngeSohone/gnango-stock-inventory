<?php

declare(strict_types=1);

namespace Gnango\Account\Interfaces\Api;

use Gnango\Account\Application\PlatformShops;
use Gnango\Account\Application\ShopOverview;
use Gnango\Account\Domain\Plan;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The platform's administrators: every shop with its owners and plan, opening one for an owner, renaming, product types, subscription. */
#[AsController]
#[Route('/api/v1/admin')]
final readonly class PlatformShopsController
{
    public function __construct(private GatewayActorResolver $actors, private PlatformShops $platform, private Clock $clock)
    {
    }

    #[Route('/shops', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $query = $request->query->get('q');
        $now = $this->clock->now();

        return new JsonResponse(array_map(static fn (ShopOverview $o): array => $o->toArray($now), $this->platform->list($this->actors->resolve($request), is_string($query) ? $query : null)), 200, ['Cache-Control' => 'no-store']);
    }

    /** Opens a shop and invites its owner (Business plan for the trial by default). The invitation is e-mailed when SMTP is configured. */
    #[Route('/shops', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $actor = $this->admin($request);
        $body = JsonBody::read($request);
        $types = $body['product_types'] ?? [];
        if (!is_array($types) || !array_is_list($types)) {
            throw new InvalidValue('product_types is a list', 'product_types');
        }
        $plan = JsonBody::optionalString($body, 'plan', 20);
        [$overview, $invitation] = $this->platform->createForOwner(
            $actor,
            JsonBody::string($body, 'name', 120),
            JsonBody::string($body, 'country', 2),
            JsonBody::string($body, 'owner_email', 254),
            JsonBody::optionalString($body, 'currency', 3),
            JsonBody::optionalInt($body, 'trial_days') ?? Plan::TRIAL_DAYS,
            $plan === null ? Plan::BUSINESS : Plan::parse($plan),
            $types,
        );
        $emailed = $this->platform->inviteOwner($overview->shop, $invitation);

        return new JsonResponse(['shop' => $overview->toArray($this->clock->now()), 'invitation_url' => $this->platform->invitationLink($invitation), 'emailed' => $emailed], 201, ['Cache-Control' => 'no-store', 'Location' => '/api/v1/admin/shops/'.$overview->shop->id]);
    }

    /** Announces every shop's profile and subscription again: a new or rebuilt consumer catches up. Safe to repeat. */
    #[Route('/shops/republish', methods: ['POST'])]
    public function republish(Request $request): JsonResponse
    {
        return new JsonResponse(['republished' => $this->platform->republishAll($this->actors->resolve($request))]);
    }

    #[Route('/shops/{id}', methods: ['GET'])]
    public function get(string $id, Request $request): JsonResponse
    {
        return $this->one($this->platform->get($this->actors->resolve($request), $id));
    }

    #[Route('/shops/{id}', methods: ['PATCH'])]
    public function rename(string $id, Request $request): JsonResponse
    {
        $actor = $this->admin($request);

        return $this->one($this->platform->rename($actor, $id, JsonBody::string(JsonBody::read($request), 'name', 120)));
    }

    #[Route('/shops/{id}/product-types', methods: ['PUT'])]
    public function productTypes(string $id, Request $request): JsonResponse
    {
        $actor = $this->admin($request);
        $types = JsonBody::read($request)['product_types'] ?? null;
        if (!is_array($types) || !array_is_list($types)) {
            throw new InvalidValue('product_types is a list', 'product_types');
        }

        return $this->one($this->platform->setProductTypes($actor, $id, $types));
    }

    /** `If-Match` (the subscription version) is optional: with it, two administrators cannot overwrite each other. */
    #[Route('/shops/{id}/subscription', methods: ['PATCH'])]
    public function subscription(string $id, Request $request): JsonResponse
    {
        $actor = $this->admin($request);
        $body = JsonBody::read($request);
        $plan = JsonBody::optionalString($body, 'plan', 20);
        $overrides = [];
        $features = $body['features'] ?? [];
        if (!is_array($features) || (array_is_list($features) && $features !== [])) {
            throw new InvalidValue('features is an object: feature => true, false or null', 'features');
        }
        foreach ($features as $feature => $on) {
            if ($on !== null && !is_bool($on)) {
                throw new InvalidValue('features is an object: feature => true, false or null', 'features');
            }
            $overrides[(string) $feature] = $on;
        }

        return $this->one($this->platform->changeSubscription(
            $actor,
            $id,
            $request->headers->has('If-Match') ? IfMatch::version($request) : null,
            $plan === null ? null : Plan::parse($plan),
            $this->date($body, 'trial_ends_at'),
            $this->date($body, 'period_start'),
            $this->date($body, 'period_end'),
            $overrides,
            $this->switch($body, 'spi'),
            $this->switch($body, 'stripe'),
        ));
    }

    /** Checked before the body is read: a caller who may not administer shops learns nothing about the validation. */
    private function admin(Request $request): Actor
    {
        $actor = $this->actors->resolve($request);
        $actor->require(Permission::SHOPS_MANAGE);

        return $actor;
    }

    private function one(ShopOverview $overview): JsonResponse
    {
        $out = $overview->toArray($this->clock->now());

        return new JsonResponse($out, 200, ['Cache-Control' => 'no-store', 'ETag' => IfMatch::etag($overview->shop->subscriptionVersion())]);
    }

    /** @param array<string, mixed> $body */
    private function date(array $body, string $key): ?\DateTimeImmutable
    {
        $value = $body[$key] ?? null;
        if ($value === null) {
            return null;
        }
        try {
            return is_string($value) ? new \DateTimeImmutable($value) : throw new \InvalidArgumentException();
        } catch (\Exception) {
            throw new InvalidValue("{$key} is a date and time like 2027-01-31T23:59:59+00:00", $key);
        }
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return ?array{bool, ?string}
     */
    private function switch(array $body, string $key): ?array
    {
        $given = $body[$key] ?? null;
        if ($given === null) {
            return null;
        }
        if (!is_array($given) || !is_bool($given['enabled'] ?? null) || (($given['account_id'] ?? null) !== null && !is_string($given['account_id']))) {
            throw new InvalidValue("{$key} is {enabled: true|false, account_id: text}", $key);
        }

        return [$given['enabled'], $given['account_id'] ?? null];
    }
}
