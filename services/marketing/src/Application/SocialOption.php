<?php

declare(strict_types=1);

namespace Gnango\Marketing\Application;

/** An account the person who signed in administers, and which of the shop's channels it can feed. */
final readonly class SocialOption
{
    /** @param list<string> $channels Channel values */
    public function __construct(public string $id, public string $name, public string $detail, public array $channels)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'detail' => $this->detail, 'channels' => $this->channels];
    }
}
