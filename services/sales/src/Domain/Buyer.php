<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

use Gnango\Kernel\Error\InvalidValue;

/** Who ordered, as they were at the time. */
final readonly class Buyer
{
    public function __construct(public string $name, public string $phone, public ?string $email = null, public ?string $handle = null)
    {
    }

    public static function of(string $name, string $phone, ?string $email = null, ?string $handle = null): self
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidValue('the buyer name has 1 to 120 characters', 'buyer.name');
        }
        $phone = (string) preg_replace('/[\s.\-()]/', '', $phone);
        if (preg_match('/^\+?[0-9]{6,20}$/', $phone) !== 1) {
            throw new InvalidValue('the phone number has 6 to 20 digits (with + for an international number)', 'buyer.phone');
        }
        $email = $email === null ? null : strtolower(trim($email));
        if ($email === '') {
            $email = null;
        }
        if ($email !== null && (mb_strlen($email) > 200 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw new InvalidValue('invalid email address', 'buyer.email');
        }
        $handle = $handle === null ? null : mb_substr(trim($handle), 0, 200);

        return new self($name, $phone, $email, $handle === '' ? null : $handle);
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return ['name' => $this->name, 'phone' => $this->phone, 'email' => $this->email, 'handle' => $this->handle];
    }
}
