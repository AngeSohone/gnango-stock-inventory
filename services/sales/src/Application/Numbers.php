<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

/** Order numbers (C-000042) and receipt numbers per year (2026-000042), per shop. */
final readonly class Numbers
{
    public function __construct(private SequenceRepository $sequences)
    {
    }

    public function order(string $shopId): string
    {
        return sprintf('C-%06d', $this->sequences->next($shopId, 'order', 0));
    }

    public function receipt(string $shopId, \DateTimeImmutable $now): string
    {
        $year = (int) $now->format('Y');

        return sprintf('%d-%06d', $year, $this->sequences->next($shopId, 'receipt', $year));
    }
}
