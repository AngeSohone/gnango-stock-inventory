<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

use Gnango\Kernel\Event\DomainEvent;

final readonly class PostPublished implements DomainEvent
{
    /** @param list<array<string, mixed>> $results */
    public function __construct(public string $postId, public string $shopId, public string $status, public array $results)
    {
    }

    public function type(): string
    {
        return 'marketing.social.post.published.v1';
    }

    public function subject(): string
    {
        return $this->postId;
    }

    public function shopId(): string
    {
        return $this->shopId;
    }

    public function data(): array
    {
        return ['post_id' => $this->postId, 'status' => $this->status, 'results' => $this->results];
    }
}
