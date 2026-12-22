<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application\Import;

use Gnango\Catalog\Domain\Category;
use Gnango\Catalog\Domain\Product;
use Gnango\Catalog\Domain\Provider;

/** What an import would do, row by row. Nothing is written until the plan has no error and the caller asks to apply it. */
final class Plan
{
    public const CREATE = 'create';
    public const UPDATE = 'update';
    public const SKIP = 'skip';
    public const ERROR = 'error';

    /** @var list<array{kind: string, line: int, name: string, action: string, message: string}> */
    public array $results = [];
    /** @var array<string, array<string, string>> kind => header => field */
    public array $mappings = [];
    /** @var array<string, list<string>> kind => the headers nobody recognised */
    public array $unmapped = [];
    public int $openingStock = 0;
    /** @var list<Category> */
    public array $newCategories = [];
    /** @var list<Provider> */
    public array $newProviders = [];
    /** @var list<Provider> */
    public array $changedProviders = [];
    /** @var list<Product> */
    public array $newProducts = [];
    /** @var list<Product> */
    public array $changedProducts = [];

    public function add(string $kind, int $line, string $name, string $action, string $message = ''): void
    {
        $this->results[] = ['kind' => $kind, 'line' => $line, 'name' => $name, 'action' => $action, 'message' => $message];
    }

    public function errors(): int
    {
        return count(array_filter($this->results, static fn (array $r): bool => $r['action'] === self::ERROR));
    }

    public function ok(): bool
    {
        return $this->errors() === 0 && array_filter($this->results, static fn (array $r): bool => in_array($r['action'], [self::CREATE, self::UPDATE], true)) !== [];
    }

    /** @return array<string, array<string, int>> kind => action => rows */
    public function counts(): array
    {
        $counts = [];
        foreach ($this->results as $r) {
            $counts[$r['kind']][$r['action']] = ($counts[$r['kind']][$r['action']] ?? 0) + 1;
        }

        return $counts;
    }
}
