<?php

declare(strict_types=1);

namespace Gnango\Inventory\Application;

use Gnango\Kernel\Error\InvalidValue;

/** Reads what the order events carry: the order (its reference) and its lines merged per variant. */
final class OrderLines
{
    /**
     * @param array<string, mixed> $envelope
     *
     * @return array{shop: string, reference: string, quantities: array<string, int>}
     */
    public static function read(array $envelope, bool $needLines = true): array
    {
        $shop = $envelope['shopid'] ?? null;
        $data = $envelope['data'] ?? null;
        $reference = is_array($data) && is_string($data['order_id'] ?? null) ? $data['order_id'] : ($envelope['subject'] ?? null);
        if (!is_string($shop) || !is_array($data) || !is_string($reference) || $reference === '') {
            throw new InvalidValue('an order event without shopid and order id');
        }
        $quantities = [];
        foreach (is_array($data['lines'] ?? null) ? $data['lines'] : [] as $line) {
            if (!is_array($line) || !is_string($line['variant_id'] ?? null) || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1) {
                throw new InvalidValue('a line needs a variant_id and a positive quantity');
            }
            $quantities[$line['variant_id']] = ($quantities[$line['variant_id']] ?? 0) + $line['quantity'];
        }
        if ($needLines && $quantities === []) {
            throw new InvalidValue('an order event without lines');
        }

        return ['shop' => $shop, 'reference' => $reference, 'quantities' => $quantities];
    }
}
