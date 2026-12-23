<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Permission;
use Gnango\Sales\Application\AdminCustomers;
use Gnango\Sales\Application\Customers;
use Gnango\Sales\Application\IdempotencyStore;
use Gnango\Sales\Application\News;
use Gnango\Sales\Application\WhatsAppConsents;
use Gnango\Sales\Domain\Customer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The shop's customer book, WhatsApp consent and news, and the platform administrators' view of every shop's customers. */
#[AsController]
#[Route('/api/v1')]
final readonly class CustomerController
{
    private const ID = ['id' => '[0-9a-fA-F-]{36}'];

    public function __construct(
        private GatewayActorResolver $actors,
        private Customers $customers,
        private WhatsAppConsents $consents,
        private News $news,
        private AdminCustomers $admin,
        private IdempotencyStore $idempotency,
        private UnitOfWork $unitOfWork,
        private Clock $clock,
    ) {
    }

    #[Route('/customers', methods: ['GET'])]
    public function list(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        [$after, $limit] = Params::page($request);
        $q = $request->query->get('q');
        if (is_string($q) && mb_strlen($q) > 100) {
            throw new InvalidValue('q is limited to 100 characters', 'q');
        }
        $items = $this->customers->list($actor, is_string($q) ? $q : null, $after, $limit);
        $body = Params::paged($items, $limit, Render::customer(...), static fn (Customer $c): string => $c->id);

        return Conditional::json($request, $body, Conditional::weak([$actor->shop(), json_encode($body, JSON_THROW_ON_ERROR)]));
    }

    #[Route('/customers', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $c = $this->customers->create($actor, self::phone($body), JsonBody::string($body, 'name', 120), JsonBody::optionalString($body, 'email', 200), self::socials($body), JsonBody::optionalString($body, 'notes', 2000));

        return $this->one($request, $c, 201);
    }

    #[Route('/customers/{id}', requirements: self::ID, methods: ['GET'])]
    public function get(string $id, Request $request): Response
    {
        $c = $this->customers->get($this->actors->resolve($request), Params::uuid($id, 'id'));

        return Conditional::json($request, Render::customer($c), Conditional::strong($c->version));
    }

    #[Route('/customers/{id}', requirements: self::ID, methods: ['PATCH'])]
    public function update(string $id, Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $version = IfMatch::version($request);
        $body = JsonBody::read($request);
        $c = $this->customers->update($actor, Params::uuid($id, 'id'), $version, JsonBody::string($body, 'name', 120), JsonBody::optionalString($body, 'email', 200), self::socials($body), JsonBody::optionalString($body, 'notes', 2000));

        return $this->one($request, $c);
    }

    #[Route('/customers/{id}/whatsapp-consent', requirements: self::ID, methods: ['PUT'])]
    public function consent(string $id, Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        if (!is_bool($body['granted'] ?? null)) {
            throw new InvalidValue('granted is true or false', 'granted');
        }

        return $this->one($request, $this->consents->set($actor, Params::uuid($id, 'id'), $body['granted']));
    }

    #[Route('/customers/{id}/whatsapp-consent/request', requirements: self::ID, methods: ['POST'])]
    public function requestConsent(string $id, Request $request): Response
    {
        return $this->one($request, $this->consents->request($this->actors->resolve($request), Params::uuid($id, 'id')));
    }

    #[Route('/whatsapp/news/audience', methods: ['GET'])]
    public function audience(Request $request): JsonResponse
    {
        return new JsonResponse(['audience' => $this->news->audience($this->actors->resolve($request))], 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    /** A second click or a retry never sends twice: the first answer is replayed. */
    #[Route('/whatsapp/news', methods: ['POST'])]
    public function sendNews(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        $key = Params::idempotencyKey($request);
        $body = JsonBody::read($request);
        $productId = Params::uuid($body['product_id'] ?? null, 'product_id');
        $shopId = $actor->shop();
        $first = $this->unitOfWork->transactional($shopId, fn (): ?array => $this->idempotency->find($shopId, 'sales.news', $key));
        if ($first !== null) {
            return new JsonResponse($first, 201, ['Cache-Control' => Conditional::NO_STORE, 'Idempotency-Replayed' => 'true']);
        }
        $result = $this->news->send($actor, $productId);
        $this->unitOfWork->transactional($shopId, fn () => $this->idempotency->remember($shopId, 'sales.news', $key, $result, $this->clock->now()));

        return new JsonResponse($result, 201, ['Cache-Control' => Conditional::NO_STORE]);
    }

    #[Route('/admin/customers', methods: ['GET'])]
    public function adminList(Request $request): JsonResponse
    {
        [$after, $limit] = Params::page($request);
        $q = $request->query->get('q');
        $found = $this->admin->list($this->actors->identity($request), is_string($q) ? $q : null, $after, $limit);
        $body = Params::paged($found, $limit, static fn (array $x): array => Render::adminCustomer($x['customer'], $x['shop_name']), static fn (array $x): string => $x['customer']->id);

        return new JsonResponse($body, 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    #[Route('/admin/customers/{id}', requirements: self::ID, methods: ['GET'])]
    public function adminGet(string $id, Request $request): JsonResponse
    {
        $found = $this->admin->get($this->actors->identity($request), Params::uuid($id, 'id'));

        return new JsonResponse(
            Render::adminCustomer($found['customer'], $found['shop_name']) + ['other_shops' => array_map(static fn (array $x): array => Render::adminCustomer($x['customer'], $x['shop_name']), $found['other_shops'])],
            200,
            ['Cache-Control' => Conditional::NO_STORE],
        );
    }

    private function one(Request $request, Customer $c, int $status = 200): Response
    {
        return Conditional::json($request, Render::customer($c), Conditional::strong($c->version), Conditional::NO_STORE, $status);
    }

    /** @param array<string, mixed> $body */
    private static function phone(array $body): string
    {
        $phone = JsonBody::string($body, 'phone', 30);
        if (mb_strlen($phone) < 4) {
            throw new InvalidValue('phone is too short', 'phone');
        }

        return $phone;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, string|null>
     */
    private static function socials(array $body): array
    {
        $raw = $body['socials'] ?? [];
        if (!is_array($raw)) {
            throw new InvalidValue('socials is {facebook?, instagram?, whatsapp?, tiktok?}', 'socials');
        }
        $socials = [];
        foreach ($raw as $channel => $handle) {
            if (!in_array($channel, ['facebook', 'instagram', 'whatsapp', 'tiktok'], true) || ($handle !== null && !is_string($handle)) || mb_strlen((string) $handle) > 200) {
                throw new InvalidValue('socials is {facebook?, instagram?, whatsapp?, tiktok?}', 'socials');
            }
            $socials[$channel] = $handle;
        }

        return $socials;
    }
}
