<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Id\Ids;

/** What a customer who paid thinks of a product, or of the shop itself (`productId` is then the shop's id): one per order and subject. */
final class Review
{
    public const COMMENT_MAX = 1000;

    public function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly string $productId,
        public readonly string $orderId,
        public readonly string $author,
        public int $rating,
        public ?string $comment,
        public readonly \DateTimeImmutable $createdAt,
        public bool $hidden = false,
    ) {
    }

    public static function write(Order $order, string $productId, int $rating, ?string $comment, \DateTimeImmutable $now): self
    {
        if (!in_array($order->status(), [OrderStatus::PAID, OrderStatus::SHIPPED], true)) {
            throw new InvalidOrderState("only a paid order can be reviewed (the order is {$order->status()->value})");
        }
        $known = $productId === $order->shopId || array_filter($order->lines, static fn (OrderLine $l): bool => $l->productId === $productId) !== [];
        if (!$known) {
            throw new NotFound('this product is not in the order');
        }

        return new self(Ids::new(), $order->shopId, $productId, $order->id, self::publicName($order->buyer->name), $rating, self::check($rating, $comment), $now);
    }

    public function isShopReview(): bool
    {
        return $this->productId === $this->shopId;
    }

    public function edit(int $rating, ?string $comment): void
    {
        $this->comment = self::check($rating, $comment);
        $this->rating = $rating;
    }

    /** `Awa Kouassi` -> `Awa K.`: a review shows the first name and the initial of the last one. */
    public static function publicName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($parts === []) {
            return '-';
        }

        return count($parts) === 1 ? mb_substr($parts[0], 0, 30) : mb_substr($parts[0], 0, 30).' '.mb_strtoupper(mb_substr($parts[count($parts) - 1], 0, 1)).'.';
    }

    private static function check(int $rating, ?string $comment): ?string
    {
        if ($rating < 1 || $rating > 5) {
            throw new InvalidValue('the rating is from 1 to 5', 'rating');
        }
        $text = $comment === null ? null : trim($comment);
        if ($text !== null && mb_strlen($text) > self::COMMENT_MAX) {
            throw new InvalidValue('the comment is at most '.self::COMMENT_MAX.' characters', 'comment');
        }

        return $text === '' ? null : $text;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->isShopReview() ? null : $this->productId,
            'order_id' => $this->orderId,
            'author' => $this->author,
            'rating' => $this->rating,
            'comment' => $this->comment,
            'hidden' => $this->hidden,
            'created_at' => $this->createdAt->format(\DATE_ATOM),
        ];
    }
}
