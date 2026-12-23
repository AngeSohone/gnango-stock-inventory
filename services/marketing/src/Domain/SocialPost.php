<?php

declare(strict_types=1);

namespace Gnango\Marketing\Domain;

use Gnango\Kernel\Event\AggregateRoot;
use Gnango\Kernel\Id\Ids;

/** The owner's own post: written in Gnango, published on the shop's Facebook Page and Instagram account, now or later. */
final class SocialPost extends AggregateRoot
{
    public const TEXT_MAX = 2200; // Instagram's caption limit, the strictest
    public const IMAGES_MAX = 10;
    public const NETWORKS = ['facebook', 'instagram'];

    /**
     * @param list<string>        $images
     * @param list<string>        $networks
     * @param list<NetworkResult> $results
     */
    private function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public string $text,
        public array $images,
        public array $networks,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?string $createdBy,
        public ?string $link,
        public readonly ?string $productId,
        private PostStatus $status,
        public ?\DateTimeImmutable $scheduledAt,
        private ?\DateTimeImmutable $publishedAt,
        private array $results,
        private int $version,
    ) {
    }

    /**
     * @param list<string> $images
     * @param list<string> $networks
     */
    public static function compose(string $shopId, string $text, array $images, array $networks, \DateTimeImmutable $now, ?string $by, ?string $link = null, ?string $productId = null, ?\DateTimeImmutable $scheduledAt = null): self
    {
        $text = trim($text);
        $photos = array_values(array_unique(array_map(self::https(...), $images)));
        $chosen = array_values(array_unique($networks));
        if ($chosen === [] || array_diff($chosen, self::NETWORKS) !== []) {
            throw MarketingError::invalidPost('choose Facebook, Instagram or both', 'networks');
        }
        if (mb_strlen($text) > self::TEXT_MAX) {
            throw MarketingError::invalidPost('the text is limited to '.self::TEXT_MAX.' characters', 'text');
        }
        if ($text === '' && $photos === []) {
            throw MarketingError::invalidPost('write something or add a photo', 'text');
        }
        if (count($photos) > self::IMAGES_MAX) {
            throw MarketingError::invalidPost('at most '.self::IMAGES_MAX.' photos', 'images');
        }
        if (in_array('instagram', $chosen, true) && $photos === []) {
            throw MarketingError::invalidPost('Instagram needs at least one photo', 'images');
        }
        if ($scheduledAt !== null && $scheduledAt <= $now) {
            throw MarketingError::invalidPost('choose a time in the future', 'scheduled_at');
        }

        return new self(Ids::new(), $shopId, $text, $photos, $chosen, $now, $by, $link === null || $link === '' ? null : self::https($link), $productId, $scheduledAt === null ? PostStatus::DRAFT : PostStatus::SCHEDULED, $scheduledAt, null, [], 1);
    }

    /**
     * @param list<string>        $images
     * @param list<string>        $networks
     * @param list<NetworkResult> $results
     */
    public static function restore(string $id, string $shopId, string $text, array $images, array $networks, \DateTimeImmutable $createdAt, ?string $createdBy, ?string $link, ?string $productId, PostStatus $status, ?\DateTimeImmutable $scheduledAt, ?\DateTimeImmutable $publishedAt, array $results, int $version): self
    {
        return new self($id, $shopId, $text, $images, $networks, $createdAt, $createdBy, $link, $productId, $status, $scheduledAt, $publishedAt, $results, $version);
    }

    public function status(): PostStatus
    {
        return $this->status;
    }

    public function version(): int
    {
        return $this->version;
    }

    /** The repository saved it: the stored version moves on. */
    public function markSaved(): void
    {
        ++$this->version;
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

    /** What goes out as the text: the owner's words, then the link that sells. */
    public function caption(): string
    {
        return $this->link === null ? $this->text : trim("{$this->text}\n\n{$this->link}");
    }

    /**
     * A copy limited to some networks: what is sent to the ones that are connected.
     *
     * @param list<string> $networks
     */
    public function onNetworks(array $networks): self
    {
        return new self($this->id, $this->shopId, $this->text, $this->images, $networks, $this->createdAt, $this->createdBy, $this->link, $this->productId, $this->status, $this->scheduledAt, $this->publishedAt, $this->results, $this->version);
    }

    public function canChange(): bool
    {
        return in_array($this->status, [PostStatus::DRAFT, PostStatus::SCHEDULED, PostStatus::FAILED], true);
    }

    public function isDue(\DateTimeImmutable $now): bool
    {
        return $this->status === PostStatus::SCHEDULED && $this->scheduledAt !== null && $this->scheduledAt <= $now;
    }

    /** Takes the new content of a post being edited (its identity, author and creation date stay); earlier results are dropped. */
    public function revise(self $fresh): void
    {
        [$this->text, $this->images, $this->networks, $this->link, $this->status, $this->scheduledAt, $this->results] = [$fresh->text, $fresh->images, $fresh->networks, $fresh->link, $fresh->status, $fresh->scheduledAt, []];
    }

    /**
     * What each network answered. Every network accepted: published; none: failed; some: partial.
     *
     * @param list<NetworkResult> $results
     */
    public function recordResults(array $results, \DateTimeImmutable $now): void
    {
        $done = array_filter($results, static fn (NetworkResult $r): bool => $r->postId !== null && $r->postId !== '');
        $this->results = $results;
        if (count($done) === count($results)) {
            [$this->status, $this->publishedAt] = [PostStatus::PUBLISHED, $now];
        } elseif ($done !== []) {
            [$this->status, $this->publishedAt] = [PostStatus::PARTIAL, $now];
        } else {
            $this->status = PostStatus::FAILED;
        }
        $this->scheduledAt = $done !== [] ? null : $this->scheduledAt;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'text' => $this->text,
            'images' => $this->images,
            'networks' => $this->networks,
            'link' => $this->link,
            'product_id' => $this->productId,
            'status' => $this->status->value,
            'scheduled_at' => $this->scheduledAt?->format(\DATE_ATOM),
            'published_at' => $this->publishedAt?->format(\DATE_ATOM),
            'created_at' => $this->createdAt->format(\DATE_ATOM),
            'results' => array_map(static fn (NetworkResult $r): array => $r->toArray(), $this->results),
        ];
    }

    private static function https(string $url): string
    {
        $clean = trim($url);
        if (parse_url($clean, \PHP_URL_SCHEME) !== 'https' || !is_string(parse_url($clean, \PHP_URL_HOST)) || mb_strlen($clean) > 1000) {
            throw MarketingError::invalidPost('photos and links must be https addresses', 'images');
        }

        return $clean;
    }
}
