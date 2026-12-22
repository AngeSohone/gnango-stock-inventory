<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Event\EventBus;
use Gnango\Kernel\Messaging\PeriodicJob;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Marketing\Domain\Network;
use Gnango\Marketing\Domain\NetworkResult;
use Gnango\Marketing\Domain\PostStatus;

/**
 * Every minute: the scheduled posts whose time has come are sent to their networks. Each post is its own
 * transaction scoped to its shop, with its row locked, so a second worker (or a retry) never posts it twice.
 */
final readonly class PublishDuePosts implements PeriodicJob
{
    private const BATCH = 20;

    public function __construct(
        private PostRepository $posts,
        private ProfileRepository $profiles,
        private PageClient $client,
        private EventBus $events,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
    ) {
    }

    public function intervalSeconds(): int
    {
        return 60;
    }

    public function __invoke(): int
    {
        $now = $this->clock->now();
        // the list crosses shops: a platform-level read; the publishing below is per shop
        $due = $this->unitOfWork->system(fn (): array => $this->posts->due($now, self::BATCH));
        $done = 0;
        foreach ($due as $candidate) {
            $done += $this->unitOfWork->transactional($candidate->shopId, function () use ($candidate): int {
                $post = $this->posts->get($candidate->shopId, $candidate->id, lock: true);
                if ($post === null || $post->status() !== PostStatus::SCHEDULED) {
                    return 0; // another worker got it first
                }
                $page = $this->profiles->page($post->shopId);
                $results = array_map(fn (Network $network): NetworkResult => $this->send($post->shopId, $network, $page, $post->text), $post->networks);
                $post->recordResults($results, $this->clock->now());
                $this->posts->save($post);
                $this->events->publish($post->pullEvents());

                return 1;
            });
        }

        return $done;
    }

    /** @param array{page_id: string, page_name: string, instagram_id: ?string, instagram_name: ?string}|null $page */
    private function send(string $shopId, Network $network, ?array $page, string $text): NetworkResult
    {
        $account = $network === Network::FACEBOOK ? ($page['page_id'] ?? null) : ($page['instagram_id'] ?? null);
        if ($account === null) {
            return new NetworkResult($network, null, "the {$network->value} account is no longer connected");
        }
        try {
            return new NetworkResult($network, $this->client->publish($shopId, $network, $account, $text));
        } catch (PageClientError $e) {
            return new NetworkResult($network, null, mb_substr($e->getMessage(), 0, 300));
        }
    }
}
