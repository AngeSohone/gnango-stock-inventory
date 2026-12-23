<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

final readonly class NetworkResult
{
    public function __construct(public string $network, public ?string $postId = null, public ?string $url = null, public ?string $error = null)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['network' => $this->network, 'post_id' => $this->postId, 'url' => $this->url, 'error' => $this->error];
    }

    /** @param array<string, mixed> $d */
    public static function fromArray(array $d): self
    {
        return new self((string) $d['network'], isset($d['post_id']) ? (string) $d['post_id'] : null, isset($d['url']) ? (string) $d['url'] : null, isset($d['error']) ? (string) $d['error'] : null);
    }
}
