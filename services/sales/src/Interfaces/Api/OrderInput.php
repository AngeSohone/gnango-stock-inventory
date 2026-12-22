<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Id\Ids;
use Gnango\Sales\Domain\Buyer;
use Gnango\Sales\Domain\DeliveryAddress;

/** Reads the parts of an order request that staff and public requests share. */
final class OrderInput
{
    /**
     * @param array<string, mixed> $body
     *
     * @return list<array{variant_id: string, quantity: int}>
     */
    public static function items(array $body): array
    {
        $raw = $body['lines'] ?? null;
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new InvalidValue('lines must be a list of {variant_id, quantity}', 'lines');
        }
        $items = [];
        foreach ($raw as $line) {
            if (!is_array($line) || !is_string($line['variant_id'] ?? null) || !Ids::isValid($line['variant_id']) || !is_int($line['quantity'] ?? null)) {
                throw new InvalidValue('each line needs a variant_id (UUID) and a whole quantity', 'lines');
            }
            $items[] = ['variant_id' => $line['variant_id'], 'quantity' => $line['quantity']];
        }

        return $items;
    }

    /** @param array<string, mixed> $body */
    public static function buyer(array $body): Buyer
    {
        $b = $body['buyer'] ?? null;
        if (!is_array($b)) {
            throw new InvalidValue('buyer is required: {name, phone}', 'buyer');
        }
        $str = static fn (string $k): ?string => isset($b[$k]) && is_string($b[$k]) ? $b[$k] : null;

        return Buyer::of($str('name') ?? '', $str('phone') ?? '', $str('email'), $str('handle'));
    }

    /** @param array<string, mixed> $body */
    public static function delivery(array $body): ?DeliveryAddress
    {
        $d = $body['delivery'] ?? null;
        if ($d === null) {
            return null;
        }
        if (!is_array($d)) {
            throw new InvalidValue('delivery is {line, city, country?, landmark?}', 'delivery');
        }
        $str = static fn (string $k): ?string => isset($d[$k]) && is_string($d[$k]) ? $d[$k] : null;

        return DeliveryAddress::of($str('line') ?? '', $str('city') ?? '', $str('country'), $str('landmark'));
    }

    /** @param array<string, mixed> $body */
    public static function note(array $body): ?string
    {
        return isset($body['note']) && is_string($body['note']) ? $body['note'] : null;
    }
}
