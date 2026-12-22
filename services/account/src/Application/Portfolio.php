<?php

declare(strict_types=1);

namespace Gnango\Account\Application;

use Gnango\Account\Domain\PortfolioLink;
use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Security\Actor;
use Gnango\Kernel\Security\Permission;

/** The private portfolio: an administrator creates a link valid for 24 hours; whoever holds it reads the page. */
final readonly class Portfolio
{
    public function __construct(private Clock $clock, private string $secret, private string $webAppUrl = 'http://localhost:5173')
    {
    }

    /** @return array{string, \DateTimeImmutable} the link to share and when it stops working */
    public function createLink(Actor $actor): array
    {
        $actor->require(Permission::SHOPS_MANAGE);
        [$token, $expires] = PortfolioLink::issue($this->secret(), $this->clock->now());

        return [rtrim($this->webAppUrl, '/').'/portfolio?t='.$token, $expires];
    }

    public function check(string $token): string
    {
        return PortfolioLink::check($this->secret, $token, $this->clock->now());
    }

    private function secret(): string
    {
        if ($this->secret === '') {
            throw new \Gnango\Kernel\Error\UpstreamError('portfolio links are not set up: PORTFOLIO_LINK_SECRET is empty', 'PORTFOLIO_UNAVAILABLE', 503);
        }

        return $this->secret;
    }
}
