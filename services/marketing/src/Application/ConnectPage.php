<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** The owner says which Facebook Page (and Instagram account) their posts go to. */
final readonly class ConnectPage
{
    public function __construct(private ProfileRepository $profiles, private UnitOfWork $unitOfWork)
    {
    }

    public function __invoke(Actor $actor, string $pageId, string $pageName, ?string $instagramId, ?string $instagramName): void
    {
        $actor->require(Permission::SOCIAL_WRITE);
        $shop = $actor->shop();
        if (preg_match('/^\d{5,30}$/', $pageId) !== 1 || ($instagramId !== null && preg_match('/^\d{5,30}$/', $instagramId) !== 1)) {
            throw new InvalidValue('a Page or Instagram id is a number of 5 to 30 digits', 'page_id');
        }
        $this->unitOfWork->transactional($shop, function () use ($shop, $pageId, $pageName, $instagramId, $instagramName): void {
            $this->profiles->known($shop) || throw new NotFound('this shop is not known to marketing yet');
            $this->profiles->connectPage($shop, $pageId, mb_substr($pageName, 0, 200), $instagramId, $instagramName === null ? null : mb_substr($instagramName, 0, 200));
        });
    }
}
