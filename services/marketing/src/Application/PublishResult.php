<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

final readonly class PublishResult
{
    /**
     * @param array<string, string> $published variant id => id on the social shop
     * @param array<string, string> $failed    variant id => reason
     */
    public function __construct(public array $published = [], public array $failed = [])
    {
    }
}
