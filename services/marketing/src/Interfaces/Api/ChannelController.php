<?php

declare(strict_types=1);

namespace Gnango\Marketing\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\GatewayActorResolver;
use Gnango\Kernel\Http\IfMatch;
use Gnango\Kernel\Http\JsonBody;
use Gnango\Kernel\Id\Ids;
use Gnango\Marketing\Application\Channels;
use Gnango\Marketing\Application\ChannelState;
use Gnango\Marketing\Application\Publishers;
use Gnango\Marketing\Application\SocialAccounts;
use Gnango\Marketing\Domain\Channel;
use Gnango\Marketing\Domain\ShopProfile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** The shop's social accounts: seen and unlinked by the owner (who signs in to prove them), linked by a platform admin. */
#[AsController]
#[Route('/api/v1')]
final readonly class ChannelController
{
    public function __construct(private GatewayActorResolver $actors, private Channels $channels, private SocialAccounts $accounts, private Publishers $publishers)
    {
    }

    #[Route('/shop/social-accounts', methods: ['GET'])]
    public function own(Request $request): Response
    {
        return $this->out($this->channels->own($this->actors->resolve($request)));
    }

    #[Route('/shop/social-accounts/connect', methods: ['POST'])]
    public function connect(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $provider = JsonBody::string(JsonBody::read($request), 'provider', 20);
        if (!in_array($provider, ['meta', 'tiktok', 'meta_pages'], true)) {
            throw new InvalidValue('provider is meta, tiktok or meta_pages', 'provider');
        }

        return self::noStore(['authorize_url' => $this->accounts->start($actor, $provider)]);
    }

    #[Route('/shop/social-accounts/connect/callback', methods: ['POST'])]
    public function callback(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $found = $this->accounts->complete($actor, JsonBody::string($body, 'code', 2000), JsonBody::string($body, 'state', 2000));

        return self::noStore(['provider' => $found->provider, 'ticket' => $found->ticket, 'options' => array_map(Views::option(...), $found->options)]);
    }

    #[Route('/shop/social-accounts/link', methods: ['POST'])]
    public function link(Request $request): Response
    {
        $actor = $this->actors->resolve($request);
        $body = JsonBody::read($request);
        $raw = $body['channels'] ?? null;
        if (!is_array($raw) || $raw === []) {
            throw new InvalidValue('choose at least one channel', 'channels');
        }
        $channels = array_map(static fn (mixed $c): Channel => is_string($c) ? (Channel::tryFrom($c) ?? throw new InvalidValue('unknown channel', 'channels')) : throw new InvalidValue('unknown channel', 'channels'), array_values($raw));
        $linked = $this->accounts->link($actor, JsonBody::string($body, 'ticket', 4000), JsonBody::string($body, 'account_id', 64), $channels, IfMatch::version($request));

        return $this->out($linked->shop, $linked->sharing);
    }

    #[Route('/shop/whatsapp-group', methods: ['PUT'])]
    public function whatsappGroup(Request $request): Response
    {
        return $this->out($this->channels->setWhatsappGroup($this->actors->resolve($request), JsonBody::optionalString(JsonBody::read($request), 'link', 300)));
    }

    #[Route('/shop/social-accounts/{channel}', methods: ['DELETE'])]
    public function unlink(string $channel, Request $request): Response
    {
        $enum = Channel::tryFrom($channel) ?? throw new InvalidValue('unknown channel', 'channel');

        return $this->out($this->channels->unlink($this->actors->resolve($request), $enum, IfMatch::version($request)));
    }

    #[Route('/admin/shops/{shopId}/channels', requirements: ['shopId' => '[0-9a-fA-F-]{36}'], methods: ['GET'])]
    public function adminGet(string $shopId, Request $request): Response
    {
        return $this->out($this->channels->forAdmin($this->actors->identity($request), $shopId));
    }

    #[Route('/admin/shops/{shopId}/channels', requirements: ['shopId' => '[0-9a-fA-F-]{36}'], methods: ['PUT'])]
    public function adminLink(string $shopId, Request $request): Response
    {
        $identity = $this->actors->identity($request);
        $body = JsonBody::read($request);
        $profiles = $body['social_profiles'] ?? null;
        if ($profiles !== null && !is_array($profiles)) {
            throw new InvalidValue('social_profiles is an object of network => handle or link', 'social_profiles');
        }
        if (!Ids::isValid($shopId)) {
            throw new InvalidValue('shop_id must be a UUID', 'shop_id');
        }
        $token = $body['meta_access_token'] ?? null;
        if ($token !== null && (!is_string($token) || mb_strlen($token) > 600)) {
            throw new InvalidValue('meta_access_token is a string of at most 600 characters', 'meta_access_token');
        }
        $shop = $this->channels->link(
            $identity,
            $shopId,
            JsonBody::optionalString($body, 'facebook_catalog_id', 64),
            JsonBody::optionalString($body, 'whatsapp_catalog_id', 64),
            JsonBody::optionalString($body, 'tiktok_shop_id', 64),
            JsonBody::optionalString($body, 'whatsapp_channel_id', 100),
            $profiles === null ? null : array_map(static fn (mixed $v): ?string => is_string($v) ? $v : null, $profiles),
            $token,
        );

        return $this->out($shop);
    }

    private function out(ShopProfile $shop, ?string $sharing = null): Response
    {
        $out = Views::shopChannels($shop, ChannelState::all($shop, $this->publishers), $sharing);

        return new JsonResponse($out, 200, ['ETag' => Conditional::strong($shop->version), 'Cache-Control' => Conditional::NO_STORE]);
    }

    /** @param array<string, mixed> $body */
    private static function noStore(array $body): Response
    {
        return new JsonResponse($body, 200, ['Cache-Control' => Conditional::NO_STORE]);
    }
}
