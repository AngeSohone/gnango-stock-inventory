<?php

declare(strict_types=1);

namespace Gnango\Inventory\Domain;

use Gnango\Kernel\Error\InvalidValue;
use Gnango\Kernel\Id\Ids;

final readonly class Location
{
    public function __construct(public string $id, public string $shopId, public string $name, public bool $isDefault, public int $version = 1)
    {
    }

    public static function create(string $shopId, string $name, bool $isDefault = false): self
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $name));
        if ($clean === '' || mb_strlen($clean) > 80) {
            throw new InvalidValue('a location name has 1 to 80 characters', 'name');
        }

        return new self(Ids::new(), $shopId, $clean, $isDefault);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'is_default' => $this->isDefault, 'version' => $this->version];
    }
}
