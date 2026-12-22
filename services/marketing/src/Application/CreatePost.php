<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Marketing\Domain\ChannelNotLinked;
use Gnango\Marketing\Domain\Network;
use Gnango\Marketing\Domain\SocialPost;

/** A draft, or a post scheduled for a time (`$publishNow`: due at once). */
final readonly class CreatePost
{
    public function __construct(private PostRepository $posts, private ProfileRepository $profiles, private Clock $clock, private UnitOfWork $unitOfWork)
    {
    }

    /** @param list<Network> $networks */
    public function __invoke(Actor $actor, string $text, array $networks, ?\DateTimeImmutable $scheduledAt = null, bool $publishNow = false): SocialPost
    {
        $actor->require(Permission::SOCIAL_WRITE);
        $shop = $actor->shop();
        $now = $this->clock->now();
        $post = SocialPost::create($shop, $text, $networks, $now, $actor->userId, $publishNow ? $now : $scheduledAt);

        return $this->unitOfWork->transactional($shop, function () use ($post, $shop, $networks): SocialPost {
            $page = $this->profiles->page($shop);
            foreach ($networks as $network) {
                $linked = $network === Network::FACEBOOK ? $page !== null : ($page['instagram_id'] ?? null) !== null;
                $linked || throw new ChannelNotLinked("connect your {$network->value} account first");
            }
            $this->posts->save($post);

            return $post;
        });
    }
}
