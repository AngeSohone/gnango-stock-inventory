<?php

declare(strict_types=1);

namespace Gnango\Kernel\Http;

use Gnango\Kernel\Error\InvalidValue;

/** Keyset pagination: the opaque cursor is the id of the last item of the previous page. */
final class Cursor
{
    public static function encode(string $id): string
    {
        return rtrim(strtr(base64_encode($id), '+/', '-_'), '=');
    }

    public static function decode(?string $cursor): ?string
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }
        $id = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($id === false || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) !== 1) {
            throw new InvalidValue('invalid cursor', 'cursor');
        }

        return $id;
    }
}
