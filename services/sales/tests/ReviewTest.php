<?php

declare(strict_types=1);

namespace Gnango\Sales\Tests;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Money\Currency;
use Gnango\Kernel\Money\Money;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\InvalidOrderState;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\OrderLine;
use Gnango\Sales\Domain\PaymentMethod;
use Gnango\Sales\Domain\Review;
use PHPUnit\Framework\TestCase;

final class ReviewTest extends TestCase
{
    private const SHOP = '0192e3a0-0000-7000-8000-0000000000a1';
    private const PRODUCT = '0192e3a0-0000-7000-8000-0000000000d1';

    private function order(bool $paid): Order
    {
        $now = new \DateTimeImmutable('2026-12-05T10:00:00+00:00');
        $order = Order::create(self::SHOP, 'C-000001', Channel::WEB, Buyer::of('Awa Kouassi Diop', '+221770000000'), [new OrderLine('v1', 'WAX', 'Wax', 1, Money::of(15000, 'XOF'), 0, self::PRODUCT)], Currency::XOF, $now);
        if ($paid) {
            $order->markPaid(PaymentMethod::CASH, '2026-000001', $now);
        }

        return $order;
    }

    public function testOnlyAPaidOrderCanBeReviewedAndTheAuthorIsAbbreviated(): void
    {
        $now = new \DateTimeImmutable();
        $review = Review::write($this->order(true), self::PRODUCT, 5, '  Superbe  ', $now);
        self::assertSame(['Awa D.', 'Superbe', false], [$review->author, $review->comment, $review->hidden]);
        self::assertFalse($review->isShopReview());
        self::assertTrue(Review::write($this->order(true), self::SHOP, 4, null, $now)->isShopReview());

        $this->expectException(InvalidOrderState::class);
        Review::write($this->order(false), self::PRODUCT, 5, null, $now);
    }

    public function testTheSubjectAndTheRatingAreChecked(): void
    {
        $order = $this->order(true);
        try {
            Review::write($order, '0192e3a0-0000-7000-8000-0000000000ee', 5, null, new \DateTimeImmutable());
            self::fail('a product outside the order cannot be reviewed');
        } catch (NotFound) {
            self::addToAssertionCount(1);
        }
        foreach ([0, 6] as $rating) {
            try {
                Review::write($order, self::PRODUCT, $rating, null, new \DateTimeImmutable());
                self::fail('rating out of range');
            } catch (InvalidValue) {
                self::addToAssertionCount(1);
            }
        }
        $review = Review::write($order, self::PRODUCT, 3, null, new \DateTimeImmutable());
        $review->edit(5, 'Finalement top');
        self::assertSame([5, 'Finalement top'], [$review->rating, $review->comment]);
    }

    public function testPublicNames(): void
    {
        self::assertSame('Awa K.', Review::publicName('Awa  Kouassi'));
        self::assertSame('Awa', Review::publicName('Awa'));
    }
}
