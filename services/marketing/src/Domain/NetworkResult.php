<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

final readonly class NetworkResult
{
    public function __construct(public Network $network, public ?string $postId = null, public ?string $error = null)
    {
    }

    public function ok(): bool
    {
        return $this->postId !== null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['network' => $this->network->value, 'post_id' => $this->postId, 'error' => $this->error];
    }
}
