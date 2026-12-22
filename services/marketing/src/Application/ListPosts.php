<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;
use Gnango\Marketing\Domain\SocialPost;

final readonly class ListPosts
{
    public function __construct(private PostRepository $posts, private UnitOfWork $unitOfWork)
    {
    }

    /** @return list<SocialPost> */
    public function __invoke(Actor $actor, int $limit = 50): array
    {
        $actor->require(Permission::SOCIAL_READ);
        $shop = $actor->shop();
        $limit = max(1, min($limit, 200));

        return $this->unitOfWork->transactional($shop, fn (): array => $this->posts->list($shop, $limit));
    }

    public function one(Actor $actor, string $id): SocialPost
    {
        $actor->require(Permission::SOCIAL_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): SocialPost => $this->posts->get($shop, $id) ?? throw new NotFound('post not found'));
    }
}
