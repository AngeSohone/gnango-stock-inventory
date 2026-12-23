<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

final readonly class Comment
{
    /** @param list<string> $replies */
    public function __construct(
        public string $id,
        public string $network,
        public string $postId,
        public string $postExcerpt,
        public string $author,
        public string $text,
        public \DateTimeImmutable $createdAt,
        public bool $replied = false, // the page / account already answered it
        public array $replies = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'network' => $this->network, 'post_id' => $this->postId, 'post_excerpt' => $this->postExcerpt, 'author' => $this->author, 'text' => $this->text, 'created_at' => $this->createdAt->format(\DATE_ATOM), 'replied' => $this->replied, 'replies' => $this->replies];
    }
}
