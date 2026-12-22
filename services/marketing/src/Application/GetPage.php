<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

final readonly class GetPage
{
    public function __construct(private ProfileRepository $profiles, private UnitOfWork $unitOfWork)
    {
    }

    /** @return array{page_id: string, page_name: string, instagram_id: ?string, instagram_name: ?string}|null */
    public function __invoke(Actor $actor): ?array
    {
        $actor->require(Permission::SOCIAL_READ);
        $shop = $actor->shop();

        return $this->unitOfWork->transactional($shop, fn (): ?array => $this->profiles->page($shop));
    }
}
