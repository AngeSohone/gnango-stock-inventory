<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Clock\Clock;
use Gnango\Kernel\Messaging\PeriodicJob;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Sales\Domain\Order;
use Psr\Log\LoggerInterface;

/**
 * Every hour: the customers whose order arrived a few days ago get the invitation email. An order is handled once: when the customer
 * left no email (or the shop does not collect any) it is marked so it is not looked at again. A failure of the email provider leaves
 * the order for the next run.
 */
final readonly class InviteReviewers implements PeriodicJob
{
    public const DELAY_DAYS = 5; // after delivery (or payment, when nothing was shipped)
    private const BATCH = 100;

    public function __construct(
        private OrderRepository $orders,
        private ShopRepository $shops,
        private ProductRepository $products,
        private OrderMailer $mailer,
        private Clock $clock,
        private UnitOfWork $unitOfWork,
        private LoggerInterface $logger,
        private string $webAppUrl,
    ) {
    }

    public function intervalSeconds(): int
    {
        return 3600;
    }

    public function __invoke(): int
    {
        $now = $this->clock->now();
        $due = $this->unitOfWork->system(fn (): array => array_map(
            static fn (Order $o): array => [$o->shopId, $o->id],
            $this->orders->dueForReview($now->sub(new \DateInterval('P'.self::DELAY_DAYS.'D')), self::BATCH),
        ));
        $sent = 0;
        foreach ($due as [$shopId, $orderId]) {
            $sent += $this->unitOfWork->transactional($shopId, function () use ($shopId, $orderId, $now): int {
                $order = $this->orders->get($shopId, $orderId, lock: true);
                $shop = $this->shops->get($shopId);
                if ($order === null || $order->reviewInvitedAt !== null) {
                    return 0;
                }
                $names = [];
                foreach (Reviews::productsOf($order) as $productId) {
                    $ref = $this->products->get($shopId, $productId);
                    if ($ref !== null) {
                        $names[] = $ref->name;
                    }
                }
                $sent = 0;
                if ($shop !== null && $shop->collectsEmail() && $order->buyer->email !== null && $names !== []) {
                    try {
                        $this->mailer->sendReviewInvitation($order, $shop, $names, rtrim($this->webAppUrl, '/').'/review/'.$order->token);
                    } catch (\Throwable $e) {
                        $this->logger->error('review invitation failed', ['order' => $order->number, 'error' => $e->getMessage()]);

                        return 0;
                    }
                    $sent = 1;
                }
                $order->reviewInvitedAt = $now;
                $this->orders->save($order);

                return $sent;
            });
        }

        return $sent;
    }
}
