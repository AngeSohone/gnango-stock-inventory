<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application\Import;

interface SpreadsheetReader
{
    /**
     * The visible sheets of a workbook, in order.
     *
     * @return list<array{name: string, rows: list<array{int, list<string>}>}> each row with its line number in the sheet
     *
     * @throws \Gnango\Catalog\Domain\CatalogError when the file is not a readable workbook
     */
    public function sheets(string $data): array;
}
