<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application\Import;

use Gnango\Catalog\Domain\CatalogError;

/** Reads an uploaded CSV (`;` or `,`, UTF-8 or Windows-1252) or Excel file into tables. */
final readonly class FileReader
{
    public const MAX_FILE_BYTES = 10 * 1024 * 1024;
    public const MAX_ROWS = 2000; // synchronous import: a larger file should be split

    public function __construct(private SpreadsheetReader $spreadsheets)
    {
    }

    /** @return non-empty-list<Table> */
    public function read(string $filename, string $data, ?string $kind = null): array
    {
        if (strlen($data) > self::MAX_FILE_BYTES) {
            throw self::invalid('the file is larger than 10 MB');
        }
        if (trim($data) === '') {
            throw self::invalid('the file is empty');
        }
        $name = mb_strtolower($filename);
        $tables = [];
        if (str_ends_with($name, '.xlsx') || str_ends_with($name, '.xlsm')) {
            $sheets = $this->spreadsheets->sheets($data);
            $byKind = [];
            foreach ($sheets as $sheet) {
                foreach (Fields::SHEETS as $k => $label) {
                    if (Fields::fold($sheet['name']) === $label) {
                        $byKind[$k] = $sheet;
                    }
                }
            }
            if ($byKind !== []) {
                $chosen = array_filter($byKind, static fn (string $k): bool => $kind === null || $kind === $k, ARRAY_FILTER_USE_KEY);
            } else {
                $chosen = $sheets === [] ? [] : [$kind ?? '' => $sheets[0]];
            }
            foreach ($chosen as $k => $sheet) {
                $table = $this->table($k === '' ? null : $k, $sheet['rows'], $sheet['name']);
                if ($table !== null) {
                    $tables[] = $table;
                }
            }
        } elseif (str_ends_with($name, '.csv') || str_ends_with($name, '.txt')) {
            $table = $this->table($kind, $this->csvRows($data), $filename);
            if ($table !== null) {
                $tables[] = $table;
            }
        } else {
            throw self::invalid('send a .csv or .xlsx file');
        }
        if ($tables === []) {
            throw self::invalid('no rows found in the file');
        }
        if (array_sum(array_map(static fn (Table $t): int => count($t->rows), $tables)) > self::MAX_ROWS) {
            throw self::invalid('at most '.self::MAX_ROWS.' rows per import: split the file');
        }

        return $tables;
    }

    /** @return list<array{int, list<string>}> */
    private function csvRows(string $data): array
    {
        $text = str_starts_with($data, "\xEF\xBB\xBF") ? substr($data, 3) : $data;
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        $sample = substr($text, 0, 4096);
        $delimiter = substr_count($sample, ';') >= substr_count($sample, ',') ? ';' : ',';
        $stream = fopen('php://memory', 'r+');
        if ($stream === false) {
            throw self::invalid('cannot read the file');
        }
        fwrite($stream, $text);
        rewind($stream);
        $rows = [];
        $line = 0;
        while (($record = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            ++$line;
            $rows[] = [$line, array_map(static fn (?string $cell): string => (string) $cell, $record)];
        }
        fclose($stream);

        return $rows;
    }

    /** @param list<array{int, list<string>}> $raw */
    private function table(?string $kind, array $raw, string $hint): ?Table
    {
        $rows = [];
        foreach ($raw as [$line, $cells]) {
            $cells = array_map(static fn (string $c): string => trim($c), $cells);
            if (array_filter($cells, static fn (string $c): bool => $c !== '') !== []) {
                $rows[] = [$line, $cells];
            }
        }
        if ($rows === []) {
            return null;
        }
        [, $headers] = array_shift($rows);
        $kind ??= Fields::detectKind($headers);
        if ($kind === null) {
            throw self::invalid("cannot tell what '{$hint}' contains: expected a column such as 'produit', 'nom' or 'categorie'");
        }
        $width = count($headers);
        $out = [];
        foreach ($rows as [$line, $cells]) {
            $cells = array_slice(array_pad($cells, $width, ''), 0, $width);
            $keyed = [];
            foreach ($headers as $i => $header) {
                $keyed[$header] = $cells[$i];
            }
            if (array_filter($keyed, static fn (string $c): bool => $c !== '') !== []) {
                $out[] = ['line' => $line, 'cells' => $keyed];
            }
        }

        return new Table($kind, $headers, $out);
    }

    private static function invalid(string $message): CatalogError
    {
        return new CatalogError($message, 'INVALID_IMPORT_FILE');
    }
}
