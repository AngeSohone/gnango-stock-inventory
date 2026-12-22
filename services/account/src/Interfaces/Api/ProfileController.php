<?php

declare(strict_types=1);

namespace Gnango\Account\Interfaces\Api;

use Gnango\Account\Application\ChangeMember;
use Gnango\Account\Application\GetShop;
use Gnango\Account\Application\Invitations;
use Gnango\Account\Application\InviteMember;
use Gnango\Account\Application\Mailer;
use Gnango\Account\Application\UpdateShop;
use Gnango\Account\Domain\Invitation;
use Gnango\Account\Domain\ProfilePatch;
use Gnango\Account\Domain\Rates;
use Gnango\Account\Domain\Shop;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Security\Permission;
use Gnango\Kernel\Security\Role;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The active shop: its profile, its team and the invitations. */
#[AsController]
#[Route('/api/v1')]
final readonly class ProfileController
{
    public function __construct(
        private GatewayActorResolver $actors,
        private GetShop $getShop,
        private UpdateShop $updateShop,
        private ChangeMember $changeMember,
        private InviteMember $inviteMember,
        private Invitations $invitations,
        private Clock $clock,
        private Mailer $mailer,
        private string $webAppUrl,
    ) {
    }

    #[Route('/shop', methods: ['GET'])]
    public function profile(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $actor->require(Permission::SHOP_READ);

        return $this->shop(($this->getShop)($actor, $actor->shop()));
    }

    #[Route('/shop', methods: ['PATCH'])]
    public function patch(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $shop = ($this->updateShop)($actor, IfMatch::version($request), $this->patchFrom($body));

        return $this->shop($shop);
    }

    #[Route('/members', methods: ['GET'])]
    public function members(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $actor->require(Permission::MEMBERS_MANAGE);

        return $this->team(($this->getShop)($actor, $actor->shop()));
    }

    #[Route('/members/{userId}', methods: ['PATCH'])]
    public function changeMember(string $userId, Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $role = JsonBody::optionalString($body, 'role', 20);
        $active = $body['active'] ?? null;
        if ($active !== null && !is_bool($active)) {
            throw new InvalidValue('active must be true or false', 'active');
        }
        $shop = ($this->changeMember)($this->actors->resolve($request), $userId, $role === null ? null : (Role::tryFrom($role) ?? throw new InvalidValue('role must be owner or vendor', 'role')), $active);

        return $this->team($shop);
    }

    #[Route('/invitations', methods: ['POST'])]
    public function invite(Request $request): JsonResponse
    {
        $body = JsonBody::read($request);
        $role = JsonBody::optionalString($body, 'role', 20) ?? 'vendor';
        $actor = $this->actors->resolve($request);
        $invitation = ($this->inviteMember)(
            $actor,
            JsonBody::string($body, 'email', 254),
            Role::tryFrom($role) ?? throw new InvalidValue('role must be owner or vendor', 'role'),
        );
        // after the commit: the invitation exists and its link is returned whatever happens to the mail
        $emailed = $this->mailer->enabled();
        if ($emailed) {
            $shop = ($this->getShop)($actor, $actor->shop());
            $this->mailer->sendInvitation($invitation->email, $shop->name(), $invitation->role->value, rtrim($this->webAppUrl, '/').'/invitations/'.$invitation->token, $shop->languages()[0] ?? 'fr', $this->inviteMember->ttlDays());
        }

        return new JsonResponse($this->invitation($invitation) + ['emailed' => $emailed], 201, ['Location' => '/api/v1/invitations/'.$invitation->id, 'Cache-Control' => 'no-store']);
    }

    #[Route('/invitations', methods: ['GET'])]
    public function pending(Request $request): JsonResponse
    {
        return new JsonResponse(array_map(static fn (Invitation $i): array => $i->toArray(), $this->invitations->pending($this->actors->resolve($request))));
    }

    #[Route('/invitations/{id}', methods: ['DELETE'])]
    public function revoke(string $id, Request $request): Response
    {
        $this->invitations->revoke($this->actors->resolve($request), $id);

        return new Response(status: 204);
    }

    #[Route('/invitations/{token}/accept', methods: ['POST'])]
    public function accept(string $token, Request $request): JsonResponse
    {
        [$shop, $role] = $this->invitations->accept($this->actors->identity($request), $token);

        return new JsonResponse(['shop_id' => $shop->id, 'name' => $shop->name(), 'role' => $role->value, 'market' => $shop->market()->value, 'currency' => $shop->currency()->value]);
    }

    private function shop(Shop $shop): JsonResponse
    {
        return new JsonResponse($shop->toArray($this->clock->now()), 200, ['ETag' => IfMatch::etag($shop->version()), 'Cache-Control' => 'private, no-cache']);
    }

    private function team(Shop $shop): JsonResponse
    {
        return new JsonResponse(array_map(static fn ($m): array => $m->toArray(), $shop->members()));
    }

    /** @return array<string, mixed> */
    private function invitation(Invitation $invitation): array
    {
        return $invitation->toArray(rtrim($this->webAppUrl, '/').'/invitations/'.$invitation->token);
    }

    /** @param array<string, mixed> $body */
    private function patchFrom(array $body): ProfilePatch
    {
        $bank = $body['bank'] ?? null;
        if ($bank !== null) {
            if (!is_array($bank) || array_is_list($bank)) {
                throw new InvalidValue('bank is an object: holder, account, bic, name', 'bank');
            }
            $bank = ['holder' => JsonBody::string($bank, 'holder', 80), 'account' => JsonBody::string($bank, 'account', 50)]
                + (($bic = JsonBody::optionalString($bank, 'bic', 11)) === null ? [] : ['bic' => $bic])
                + (($name = JsonBody::optionalString($bank, 'name', 80)) === null ? [] : ['name' => $name]);
        }

        return new ProfilePatch(
            name: JsonBody::optionalString($body, 'name', 120),
            slug: JsonBody::optionalString($body, 'slug', 40),
            currency: JsonBody::optionalString($body, 'currency', 3),
            taxBp: array_key_exists('tax_rate', $body) && $body['tax_rate'] !== null ? Rates::parse($body['tax_rate']) : null,
            languages: JsonBody::optionalStrings($body, 'languages'),
            returnWindowDays: JsonBody::optionalInt($body, 'return_window_days'),
            deliveryFee: JsonBody::optionalInt($body, 'delivery_fee'),
            freeDeliveryFrom: JsonBody::optionalInt($body, 'free_delivery_from'),
            clearFreeDelivery: JsonBody::flag($body, 'clear_free_delivery'),
            expressFee: JsonBody::optionalInt($body, 'express_fee'),
            clearExpress: JsonBody::flag($body, 'clear_express'),
            logo: JsonBody::optionalString($body, 'logo', 512),
            clearLogo: JsonBody::flag($body, 'clear_logo'),
            paypal: JsonBody::optionalString($body, 'paypal', 200),
            clearPaypal: JsonBody::flag($body, 'clear_paypal'),
            bank: $bank,
            clearBank: JsonBody::flag($body, 'clear_bank'),
            siret: JsonBody::optionalString($body, 'siret', 30),
        );
    }
}
