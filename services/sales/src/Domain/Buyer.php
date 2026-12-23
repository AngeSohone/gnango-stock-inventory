<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

/** Who ordered, as they were at the time (the customer book may change later). */
final readonly class Buyer
{
    public function __construct(public string $customerId, public string $name, public string $phone, public ?string $socialHandle = null, public ?string $email = null)
    {
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return ['customer_id' => $this->customerId, 'name' => $this->name, 'phone' => $this->phone, 'social_handle' => $this->socialHandle, 'email' => $this->email];
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        $text = static fn (string $key): ?string => isset($row[$key]) && is_string($row[$key]) ? $row[$key] : null;

        return new self($text('customer_id') ?? '', $text('name') ?? '', $text('phone') ?? '', $text('social_handle'), $text('email'));
    }
}
