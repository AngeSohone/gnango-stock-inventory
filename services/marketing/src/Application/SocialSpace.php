<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Marketing\Domain\Comment;
use Gnango\Marketing\Domain\MarketingError;
use Gnango\Marketing\Domain\NetworkResult;
use Gnango\Marketing\Domain\PostStatus;
use Gnango\Marketing\Domain\ShopProfile;
use Gnango\Marketing\Domain\SocialPost;

/**
 * The owner's social space: write a post once, publish it now or later on the shop's Facebook Page and Instagram account, read
 * the comments under the latest posts and answer them. Owner-only (`CAMPAIGNS_PUBLISH`): what goes out is public and speaks for
 * the shop.
 */
final readonly class SocialSpace
{
    public const REPLY_MAX = 1000;
    private const COMMENT_ID = '/^[0-9A-Za-z_\-]{1,80}$/';

    public function __construct(
        private UnitOfWork $unitOfWork,
        private ShopRepository $shops,
        private SocialPostRepository $posts,
        private SecretBox $secrets,
        private Sealer $sealer,
        private Signer $signer,
        private PageClient $client,
        private Clock $clock,
    ) {
    }

    /** What the space shows before anything is written: which networks are connected. */
    public function space(Actor $actor): ShopProfile
    {
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, fn (): ShopProfile => $this->shops->lock($shopId));
    }

    /**
     * @param list<string> $images
     * @param list<string> $networks
     */
    public function compose(Actor $actor, string $text, array $images, array $networks, ?string $link = null, ?string $productId = null, ?\DateTimeImmutable $scheduledAt = null, bool $publishNow = false): SocialPost
    {
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        $shopId = $actor->shop();
        $now = $this->clock->now();
        $post = SocialPost::compose($shopId, $text, $images, $networks, $now, $actor->userId, $link, $productId, $scheduledAt);

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $post, $publishNow, $scheduledAt, $now): SocialPost {
            $shop = $this->shops->lock($shopId);
            if (($publishNow || $scheduledAt !== null) && array_diff($post->networks, $shop->networksConnected()) !== []) {
                throw MarketingError::pageNotConnected('connect the Facebook Page (and Instagram) before publishing');
            }
            if ($publishNow) {
                $this->send($shop, $post, $now);
            }
            $this->posts->add($post);

            return $post;
        });
    }

    /**
     * Change a draft or scheduled post, or send it now.
     *
     * @param list<string> $images
     * @param list<string> $networks
     */
    public function update(Actor $actor, string $id, string $text, array $images, array $networks, ?string $link, ?\DateTimeImmutable $scheduledAt, bool $publishNow): SocialPost
    {
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        $shopId = $actor->shop();
        $now = $this->clock->now();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $id, $text, $images, $networks, $link, $scheduledAt, $publishNow, $now): SocialPost {
            $current = $this->posts->get($shopId, $id) ?? throw new NotFound('post not found');
            if (!$current->canChange()) {
                throw new MarketingError('a published post cannot be changed here', 'POST_NOT_EDITABLE');
            }
            $fresh = SocialPost::compose($shopId, $text, $images, $networks, $now, $current->createdBy, $link, $current->productId, $scheduledAt);
            $shop = $this->shops->lock($shopId);
            if (($publishNow || $scheduledAt !== null) && array_diff($fresh->networks, $shop->networksConnected()) !== []) {
                throw MarketingError::pageNotConnected('connect the Facebook Page (and Instagram) before publishing');
            }
            $current->revise($fresh);
            if ($publishNow) {
                $this->send($shop, $current, $now);
            }
            $this->posts->save($current);

            return $current;
        });
    }

    /** @return list<SocialPost> */
    public function list(Actor $actor, int $limit = 50): array
    {
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, fn (): array => $this->posts->search($shopId, $limit));
    }

    /** Drafts, scheduled and failed posts. A published post is deleted on the network itself. */
    public function delete(Actor $actor, string $id): void
    {
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        $shopId = $actor->shop();
        $this->unitOfWork->transactional($shopId, function () use ($shopId, $id): void {
            $post = $this->posts->get($shopId, $id) ?? throw new NotFound('post not found');
            if (!$post->canChange()) {
                throw new MarketingError('a published post cannot be deleted here', 'POST_NOT_EDITABLE');
            }
            $this->posts->delete($shopId, $id);
        });
    }

    /** @return list<Comment> */
    public function comments(Actor $actor, int $limit = 60): array
    {
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        $shopId = $actor->shop();
        $shop = $this->unitOfWork->transactional($shopId, fn (): ?ShopProfile => $this->shops->get($shopId));
        if ($shop === null || $shop->networksConnected() === []) {
            return [];
        }

        return $this->mapUnavailable(fn (): array => $this->client->comments($shop, $this->token($shop), $shop->networksConnected(), $limit));
    }

    public function reply(Actor $actor, string $network, string $commentId, string $text): string
    {
        $actor->require(Permission::CAMPAIGNS_PUBLISH);
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::REPLY_MAX) {
            throw MarketingError::invalidPost('a reply has 1 to '.self::REPLY_MAX.' characters', 'text');
        }
        if (preg_match(self::COMMENT_ID, $commentId) !== 1) {
            throw MarketingError::invalidPost('unknown comment', 'comment_id');
        }
        $shopId = $actor->shop();
        $shop = $this->unitOfWork->transactional($shopId, fn (): ?ShopProfile => $this->shops->get($shopId));
        if ($shop === null || !in_array($network, $shop->networksConnected(), true)) {
            throw MarketingError::pageNotConnected('this network is not connected');
        }

        return $this->mapUnavailable(fn (): string => $this->client->reply($shop, $this->token($shop), $network, $commentId, $text));
    }

    /**
     * Step 3 of the Page sign-in: the owner chose one of the Pages the network showed them. The Page's own token (read at
     * sign-in, travelling sealed in the ticket) is sealed again for storage.
     */
    public function linkPage(Actor $actor, string $ticket, string $accountId): ShopProfile
    {
        $actor->require(Permission::CHANNELS_MANAGE);
        $claims = $this->signer->verify($ticket);
        if ($claims === null || ($claims['k'] ?? null) !== 'ticket' || ($claims['provider'] ?? null) !== 'meta_pages' || ($claims['shop'] ?? null) !== $actor->shop() || ($claims['user'] ?? null) !== $actor->userId) {
            throw MarketingError::loginRefused('this selection expired: sign in again');
        }
        if (!is_array($claims['ids'] ?? null) || !array_key_exists($accountId, $claims['ids'])) {
            throw MarketingError::loginRefused('that Page was not among those you administer');
        }
        $sealed = (string) ($claims['grant'] ?? '');
        $grant = $sealed !== '' ? $this->sealer->open($sealed, SocialAccounts::TICKET_TTL) : null;
        $pages = $grant !== null && $grant !== '' ? json_decode($grant, true) : [];
        $page = is_array($pages) ? ($pages[$accountId] ?? null) : null;
        if (!is_array($page) || !is_string($page['t'] ?? null)) {
            throw MarketingError::loginRefused('that Page was not among those you administer');
        }
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId, $accountId, $page): ShopProfile {
            $shop = $this->shops->lock($shopId);
            $shop->connectPage($accountId, (string) ($page['n'] ?? $accountId), $this->secrets->seal($page['t']), ($page['ig'] ?? '') !== '' ? (string) $page['ig'] : null, ($page['in'] ?? '') !== '' ? (string) $page['in'] : null);
            $this->shops->save($shop);

            return $shop;
        });
    }

    public function disconnectPage(Actor $actor): ShopProfile
    {
        $actor->require(Permission::CHANNELS_MANAGE);
        $shopId = $actor->shop();

        return $this->unitOfWork->transactional($shopId, function () use ($shopId): ShopProfile {
            $shop = $this->shops->lock($shopId);
            $shop->disconnectPage();
            $this->shops->save($shop);

            return $shop;
        });
    }

    /** Periodic job body: the scheduled posts whose time has come. */
    public function publishDue(): int
    {
        $now = $this->clock->now();
        $due = $this->unitOfWork->system(fn (): array => array_map(static fn (SocialPost $p): array => [$p->id, $p->shopId], $this->posts->due($now, 50)));
        $sent = 0;
        foreach ($due as [$id, $shopId]) {
            $sent += $this->unitOfWork->transactional($shopId, function () use ($id, $shopId, $now): int {
                $post = $this->posts->get($shopId, $id);
                if ($post === null || $post->status() !== PostStatus::SCHEDULED) {
                    return 0;
                }
                $this->send($this->shops->lock($shopId), $post, $now);
                $this->posts->save($post);

                return 1;
            });
        }

        return $sent;
    }

    /** Publish on each network and keep what happened, per network: one refusal never hides the other. */
    private function send(ShopProfile $shop, SocialPost $post, \DateTimeImmutable $now): void
    {
        $connected = $shop->networksConnected();
        $missing = array_values(array_filter($post->networks, static fn (string $n): bool => !in_array($n, $connected, true)));
        $sendable = array_values(array_filter($post->networks, static fn (string $n): bool => in_array($n, $connected, true)));
        try {
            $done = $sendable !== [] ? $this->client->publish($shop, $this->token($shop), $post->onNetworks($sendable)) : [];
        } catch (ChannelUnavailable|MarketingError $e) {
            $done = array_map(static fn (string $n): NetworkResult => new NetworkResult($n, error: mb_substr($e->getMessage(), 0, 200)), $sendable);
        }
        foreach ($missing as $network) {
            $done[] = new NetworkResult($network, error: 'this network is not connected');
        }
        $post->recordResults($done, $now);
    }

    private function token(ShopProfile $shop): string
    {
        $opened = $shop->pageTokenSealed !== null ? $this->secrets->open($shop->pageTokenSealed) : null;
        if ($opened === null || $opened === '' || $shop->pageId === null) {
            throw MarketingError::pageNotConnected('connect your Facebook Page first');
        }

        return $opened;
    }

    /**
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    private function mapUnavailable(callable $call): mixed
    {
        try {
            return $call();
        } catch (ChannelUnavailable $e) {
            throw new MarketingError($e->getMessage(), 'CHANNEL_UNAVAILABLE');
        }
    }
}
