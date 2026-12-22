<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application\Import;

/** What one sheet or CSV holds: its headers, and each row (with its line in the file) keyed by the file's own headers. */
final class Table
{
    /**
     * @param list<string>                                         $headers
     * @param list<array{line: int, cells: array<string, string>}> $rows
     */
    public function __construct(public readonly string $kind, public readonly array $headers, public array $rows)
    {
    }
}
