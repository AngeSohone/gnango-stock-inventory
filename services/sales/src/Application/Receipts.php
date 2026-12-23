<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

use Gnango\Kernel\Error\NotFound;
use Gnango\Kernel\Persistence\UnitOfWork;
use Gnango\Sales\Domain\Sale;
use Gnango\Sales\Domain\ShopProfile;

/** A receipt is shared by its token: the page, and the PDF. */
final readonly class Receipts
{
    public function __construct(private SaleRepository $sales, private ShopRepository $shops, private ReceiptRenderer $renderer, private UnitOfWork $unitOfWork)
    {
    }

    /** @return array{0: Sale, 1: ShopProfile} */
    public function get(string $token): array
    {
        $found = $this->unitOfWork->system(function () use ($token): ?array {
            $sale = strlen($token) >= 10 && strlen($token) <= 64 ? $this->sales->byToken($token) : null;

            return $sale === null ? null : [$sale, $this->shops->get($sale->shopId) ?? new ShopProfile($sale->shopId)];
        });

        return $found ?? throw new NotFound('receipt not found');
    }

    /** @return array{0: Sale, 1: string} */
    public function pdf(string $token): array
    {
        [$sale, $shop] = $this->get($token);

        return [$sale, $this->renderer->pdf($sale, $shop)];
    }
}
