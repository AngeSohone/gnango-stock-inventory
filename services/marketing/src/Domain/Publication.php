<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

/** What one publishing of a campaign on one channel did. */
final readonly class Publication
{
    /**
     * @param array<string, string> $published variant id => id on the social shop
     * @param array<string, string> $failed    variant id => reason
     */
    public function __construct(
        public Channel $channel,
        public \DateTimeImmutable $publishedAt,
        public string $publishedBy,
        public array $published,
        public array $failed,
        public bool $sandbox = false,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['channel' => $this->channel->value, 'published_at' => $this->publishedAt->format(\DATE_ATOM), 'published_by' => $this->publishedBy, 'published' => (object) $this->published, 'failed' => (object) $this->failed, 'sandbox' => $this->sandbox];
    }

    /** @param array<string, mixed> $d */
    public static function fromArray(array $d): self
    {
        return new self(Channel::from((string) $d['channel']), new \DateTimeImmutable((string) $d['published_at']), (string) $d['published_by'], array_map('strval', (array) $d['published']), array_map('strval', (array) $d['failed']), (bool) ($d['sandbox'] ?? false));
    }
}
