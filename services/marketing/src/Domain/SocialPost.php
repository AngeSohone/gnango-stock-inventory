<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;

/** A post the owner writes in Gnango and publishes on their Facebook Page and/or Instagram account, now or later. */
final class SocialPost extends AggregateRoot
{
    public const TEXT_MAX = 2200; // Instagram's caption limit, the strictest

    /**
     * @param list<Network>       $networks
     * @param list<NetworkResult> $results
     */
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $text,
        public readonly array $networks,
        private PostStatus $status,
        public readonly ?\DateTimeImmutable $scheduledAt,
        private ?\DateTimeImmutable $publishedAt,
        private array $results,
        public readonly ?string $createdBy,
        public readonly \DateTimeImmutable $createdAt,
        private int $version,
    ) {
    }

    /** @param list<Network> $networks */
    public static function create(string $shopId, string $text, array $networks, \DateTimeImmutable $now, ?string $createdBy, ?\DateTimeImmutable $scheduledAt = null): self
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::TEXT_MAX) {
            throw new InvalidValue('the text has 1 to '.self::TEXT_MAX.' characters', 'text');
        }
        $networks = array_values(array_unique($networks, SORT_REGULAR));
        if ($networks === []) {
            throw new InvalidValue('choose at least one network', 'networks');
        }
        if ($scheduledAt !== null && $scheduledAt < $now) {
            throw new InvalidValue('a post cannot be scheduled in the past', 'scheduled_at');
        }

        return new self(Ids::new(), $shopId, $text, $networks, $scheduledAt === null ? PostStatus::DRAFT : PostStatus::SCHEDULED, $scheduledAt, null, [], $createdBy, $now, 1);
    }

    /**
     * Rebuilds a stored post: no validation and no event.
     *
     * @param list<Network>       $networks
     * @param list<NetworkResult> $results
     */
    public static function restore(string $id, string $shopId, string $text, array $networks, PostStatus $status, ?\DateTimeImmutable $scheduledAt, ?\DateTimeImmutable $publishedAt, array $results, ?string $createdBy, \DateTimeImmutable $createdAt, int $version): self
    {
        return new self($id, $shopId, $text, $networks, $status, $scheduledAt, $publishedAt, $results, $createdBy, $createdAt, $version);
    }

    public function status(): PostStatus
    {
        return $this->status;
    }

    public function version(): int
    {
        return $this->version;
    }

    public function publishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    /** @return list<NetworkResult> */
    public function results(): array
    {
        return $this->results;
    }

    public function isDue(\DateTimeImmutable $now): bool
    {
        return $this->status === PostStatus::SCHEDULED && $this->scheduledAt !== null && $this->scheduledAt <= $now;
    }

    /**
     * What each network answered. Every network accepted: published; none: failed; some: partial.
     *
     * @param list<NetworkResult> $results
     */
    public function recordResults(array $results, \DateTimeImmutable $now): void
    {
        if ($this->status !== PostStatus::SCHEDULED) {
            throw new InvalidValue("a {$this->status->value} post cannot be published", 'status');
        }
        $accepted = count(array_filter($results, static fn (NetworkResult $r): bool => $r->ok()));
        $this->status = match (true) {
            $accepted === count($results) && $accepted > 0 => PostStatus::PUBLISHED,
            $accepted === 0 => PostStatus::FAILED,
            default => PostStatus::PARTIAL,
        };
        $this->results = $results;
        $this->publishedAt = $accepted > 0 ? $now : null;
        ++$this->version;
        if ($accepted > 0) {
            $this->record(new PostPublished($this->id, $this->shopId, $this->status->value, array_map(static fn (NetworkResult $r): array => $r->toArray(), $results)));
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'text' => $this->text,
            'networks' => array_map(static fn (Network $n): string => $n->value, $this->networks),
            'status' => $this->status->value,
            'scheduled_at' => $this->scheduledAt?->format(\DATE_ATOM),
            'published_at' => $this->publishedAt?->format(\DATE_ATOM),
            'results' => array_map(static fn (NetworkResult $r): array => $r->toArray(), $this->results),
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'version' => $this->version,
        ];
    }
}
