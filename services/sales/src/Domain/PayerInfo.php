<?php

declare(strict_types=1);

namespace Gnango\Sales\Domain;

/** What the payment provider says about who paid, cleaned: every field is optional. */
final readonly class PayerInfo
{
    public function __construct(public ?string $name = null, public ?string $email = null, public ?string $country = null, public ?string $city = null, public ?string $phone = null)
    {
    }

    public static function clean(mixed $name = null, mixed $email = null, mixed $country = null, mixed $city = null, mixed $phone = null): self
    {
        $text = static fn (mixed $v, int $max): ?string => is_string($v) && ($t = mb_substr(trim($v), 0, $max)) !== '' ? $t : null;
        $mail = $text($email, 200);
        $code = $text($country, 2);

        return new self(
            $text($name, 120),
            $mail !== null && str_contains($mail, '@') ? strtolower($mail) : null,
            $code !== null && strlen($code) === 2 && ctype_alpha($code) ? strtoupper($code) : null,
            $text($city, 120),
            $text($phone, 30),
        );
    }

    public function known(): bool
    {
        return $this->name !== null || $this->email !== null || $this->country !== null || $this->city !== null;
    }
}
