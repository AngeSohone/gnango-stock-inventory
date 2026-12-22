<?php

declare(strict_types=1);

namespace Gnango\Kernel\Id;

use Symfony\Component\Uid\Uuid;

final class Ids
{
    /** A time-ordered UUID (v7): sortable, index-friendly. */
    public static function new(): string
    {
        return Uuid::v7()->toRfc4122();
    }

    public static function isValid(string $value): bool
    {
        return Uuid::isValid($value);
    }
}
