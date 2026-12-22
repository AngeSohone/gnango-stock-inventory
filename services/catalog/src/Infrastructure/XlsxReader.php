<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Gnango\Catalog\Application\Import\SpreadsheetReader;
use Gnango\Catalog\Domain\CatalogError;

/** Reads the values of an .xlsx workbook (a zip of XML files) without any library: shared strings, inline strings, numbers. */
final class XlsxReader implements SpreadsheetReader
{
    private const MAX_XML_BYTES = 60 * 1024 * 1024; // refuse zip bombs

    public function sheets(string $data): array
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        if ($path === false) {
            throw $this->unreadable();
        }
        try {
            file_put_contents($path, $data);
            $zip = new \ZipArchive();
            if ($zip->open($path) !== true) {
                throw $this->unreadable();
            }
            try {
                return $this->read($zip);
            } finally {
                $zip->close();
            }
        } finally {
            unlink($path);
        }
    }

    /** @return list<array{name: string, rows: list<array{int, list<string>}>}> */
    private function read(\ZipArchive $zip): array
    {
        $workbook = $this->xml($zip, 'xl/workbook.xml');
        $relations = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
        $targets = [];
        foreach ($relations->Relationship ?? [] as $relation) {
            $targets[(string) $relation['Id']] = ltrim((string) $relation['Target'], '/');
        }
        $strings = $this->sharedStrings($zip);
        $sheets = [];
        $workbook->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        foreach ($workbook->xpath('//m:sheets/m:sheet') ?: [] as $sheet) {
            if ((string) $sheet['state'] === 'hidden' || (string) $sheet['state'] === 'veryHidden') {
                continue;
            }
            $id = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            $target = $targets[$id] ?? null;
            if ($target === null) {
                continue;
            }
            $file = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
            $sheets[] = ['name' => (string) $sheet['name'], 'rows' => $this->rows($this->xml($zip, $file), $strings)];
        }

        return $sheets;
    }

    /** @return list<string> */
    private function sharedStrings(\ZipArchive $zip): array
    {
        if ($zip->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }
        $xml = $this->xml($zip, 'xl/sharedStrings.xml');
        $strings = [];
        foreach ($xml->si ?? [] as $si) {
            $strings[] = $this->richText($si);
        }

        return $strings;
    }

    private function richText(\SimpleXMLElement $node): string
    {
        $text = '';
        if (isset($node->t)) {
            $text .= (string) $node->t;
        }
        foreach ($node->r ?? [] as $run) {
            $text .= (string) $run->t;
        }

        return $text;
    }

    /**
     * @param list<string> $strings
     *
     * @return list<array{int, list<string>}>
     */
    private function rows(\SimpleXMLElement $sheet, array $strings): array
    {
        $rows = [];
        foreach ($sheet->sheetData->row ?? [] as $row) {
            $line = (int) $row['r'];
            $cells = [];
            $position = 0;
            foreach ($row->c as $cell) {
                $column = $this->column((string) $cell['r'], $position);
                $position = $column + 1;
                $cells[$column] = $this->value($cell, $strings);
            }
            if ($cells === []) {
                continue;
            }
            $dense = [];
            for ($i = 0, $last = max(array_keys($cells)); $i <= $last; ++$i) {
                $dense[] = $cells[$i] ?? '';
            }
            $rows[] = [$line === 0 ? count($rows) + 1 : $line, $dense];
            if (count($rows) > 5000) {
                break; // the importer refuses more than 2000 rows anyway
            }
        }

        return $rows;
    }

    /** @param list<string> $strings */
    private function value(\SimpleXMLElement $cell, array $strings): string
    {
        $type = (string) $cell['t'];
        if ($type === 'inlineStr') {
            return $this->richText($cell->is);
        }
        $raw = (string) $cell->v;

        return match ($type) {
            's' => $strings[(int) $raw] ?? '',
            'b' => $raw === '1' ? 'TRUE' : 'FALSE',
            'str', 'e' => $raw,
            default => $this->number($raw),
        };
    }

    private function number(string $raw): string
    {
        if ($raw === '' || !is_numeric($raw) || !str_contains(strtoupper($raw), 'E')) {
            return $raw;
        }

        return rtrim(rtrim(sprintf('%.10F', (float) $raw), '0'), '.');
    }

    /** 0-based column of a reference like "AB12" (falls back to the next position when absent). */
    private function column(string $reference, int $fallback): int
    {
        if (preg_match('/^([A-Z]+)/', $reference, $m) !== 1) {
            return $fallback;
        }
        $index = 0;
        foreach (str_split($m[1]) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }

    private function xml(\ZipArchive $zip, string $name): \SimpleXMLElement
    {
        $stat = $zip->statName($name);
        if ($stat === false || $stat['size'] > self::MAX_XML_BYTES) {
            throw $this->unreadable();
        }
        $content = $zip->getFromName($name);
        $previous = libxml_use_internal_errors(true);
        $xml = $content === false ? false : simplexml_load_string($content, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            throw $this->unreadable();
        }

        return $xml;
    }

    private function unreadable(): CatalogError
    {
        return new CatalogError('this is not a readable .xlsx file', 'INVALID_IMPORT_FILE');
    }
}
