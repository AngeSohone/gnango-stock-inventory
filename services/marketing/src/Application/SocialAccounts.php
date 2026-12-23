<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\VersionConflict;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Marketing\Domain\Channel;
use Gnango\Marketing\Domain\MarketingError;

/**
 * The owner proves which Facebook catalogue / TikTok shop is theirs by signing in to the network. Three steps, nothing stored in
 * between (the state and the ticket are signed): start (a signed `state` bound to the shop, the user and the network), complete
 * (the accounts they administer are read, a ticket lists exactly those), link (the owner picked one: linked as proved by login).
 */
final readonly class SocialAccounts
{
    public const STATE_TTL = 600; // seconds: long enough to sign in and accept permissions
    public const TICKET_TTL = 600;

    public function __construct(
        private UnitOfWork $unitOfWork,
        private ShopRepository $shops,
        private Channels $channels,
        private SocialLogins $logins,
        private Signer $signer,
        private Sealer $sealer,
        private SecretBox $secrets,
        private Settings $settings,
        private Clock $clock,
    ) {
    }

    public function start(Actor $actor, string $provider): string
    {
        $actor->require(Permission::CHANNELS_MANAGE);
        $login = $this->login($provider);
        $state = $this->signer->sign(['k' => 'state', 'shop' => $actor->shop(), 'user' => $actor->userId, 'provider' => $provider], self::STATE_TTL);

        return $login->authorizeUrl($state, $this->settings->redirectUri());
    }

    public function complete(Actor $actor, string $code, string $state): LoginAccounts
    {
        $actor->require(Permission::CHANNELS_MANAGE);
        $claims = $this->signer->verify($state);
        // the state was issued to this very person for this very shop: a code and state captured elsewhere, or a link sent to
        // someone else, is refused
        if ($claims === null || ($claims['k'] ?? null) !== 'state' || ($claims['shop'] ?? null) !== $actor->shop() || ($claims['user'] ?? null) !== $actor->userId) {
            throw MarketingError::loginRefused('this sign-in was not started by you for this shop, or it expired');
        }
        $provider = (string) ($claims['provider'] ?? '');
        $login = $this->login($provider);
        try {
            $session = $login->accounts($code, $this->settings->redirectUri());
        } catch (SocialLoginFailed $e) {
            throw MarketingError::loginRefused("{$provider} refused the sign-in: {$e->getMessage()}");
        }
        $ids = [];
        foreach ($session->options as $option) {
            $ids[$option->id] = $option->channels;
        }
        $ticket = $this->signer->sign([
            'k' => 'ticket',
            'shop' => $actor->shop(),
            'user' => $actor->userId,
            'provider' => $provider,
            'ids' => (object) $ids,
            // the network's user token, needed once to share the chosen catalogue with Gnango: encrypted, so neither the browser
            // nor the logs can read it, and it dies with the ticket
            'grant' => $session->grant !== '' ? $this->sealer->seal($session->grant) : '',
        ], self::TICKET_TTL);

        return new LoginAccounts($ticket, $provider, $session->options);
    }

    /** @param list<Channel> $channels */
    public function link(Actor $actor, string $ticket, string $accountId, array $channels, int $expectedVersion): LinkedAccount
    {
        $actor->require(Permission::CHANNELS_MANAGE);
        $claims = $this->signer->verify($ticket);
        if ($claims === null || ($claims['k'] ?? null) !== 'ticket' || ($claims['shop'] ?? null) !== $actor->shop() || ($claims['user'] ?? null) !== $actor->userId) {
            throw MarketingError::loginRefused('this selection expired: sign in again');
        }
        $offered = is_array($claims['ids'] ?? null) ? $claims['ids'] : [];
        $allowed = is_array($offered[$accountId] ?? null) ? $offered[$accountId] : [];
        $wanted = array_map(static fn (Channel $c): string => $c->value, $channels);
        if ($channels === [] || array_diff($wanted, $allowed) !== []) {
            // only what the network showed the signed-in person, for the channels it can feed
            throw MarketingError::loginRefused('that account was not among those you administer');
        }
        $shopId = $actor->shop();
        $this->channels->ensureUnclaimed($shopId, [$accountId]);
        // the owner's own token publishes for this shop: no need to share the catalogue with Gnango's business
        $longLived = $this->longLived($claims);
        $sharing = $longLived !== null ? SocialLogin::SHARE_NOT_NEEDED : $this->share($claims, $accountId);

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $channels, $accountId, $longLived, $expectedVersion, $sharing): LinkedAccount {
            $shop = $this->shops->lock($shopId);
            if ($shop->version !== $expectedVersion) {
                throw new VersionConflict('the social accounts changed meanwhile');
            }
            foreach ($channels as $channel) {
                $shop->attach($channel, $accountId);
            }
            if ($longLived !== null && in_array(Channel::TIKTOK, $channels, true)) {
                $shop->setTiktokToken($this->secrets->seal($longLived->token), $longLived->expiresAt);
            } elseif ($longLived !== null) {
                $shop->setMetaToken($this->secrets->seal($longLived->token), '…'.substr($longLived->token, -4), $longLived->expiresAt);
            }
            ++$shop->version;
            $this->shops->save($shop);

            return new LinkedAccount($shop, $sharing);
        });
    }

    /** @param array<string, mixed> $claims */
    private function grant(array $claims): string
    {
        $sealed = (string) ($claims['grant'] ?? '');

        return $sealed !== '' ? ($this->sealer->open($sealed, self::TICKET_TTL) ?? '') : '';
    }

    /** @param array<string, mixed> $claims */
    private function longLived(array $claims): ?LongLivedToken
    {
        $login = $this->logins->get((string) ($claims['provider'] ?? ''));
        $grant = $this->grant($claims);
        if ($login === null || $grant === '') {
            return null;
        }

        return $login->longLivedToken($grant, $this->clock->now());
    }

    /**
     * Let Gnango's business publish into the account the owner just proved is theirs.
     *
     * @param array<string, mixed> $claims
     */
    private function share(array $claims, string $accountId): string
    {
        $login = $this->logins->get((string) ($claims['provider'] ?? ''));

        return $login === null ? SocialLogin::SHARE_MANUAL : $login->share($this->grant($claims), $accountId);
    }

    private function login(string $provider): SocialLogin
    {
        return $this->logins->get($provider) ?? throw new MarketingError("sign-in with {$provider} is not configured on this platform", 'SOCIAL_LOGIN_UNAVAILABLE');
    }
}
