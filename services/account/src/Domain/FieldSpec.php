<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

/** One setting of a provider: its name, whether it is a secret, and the format it must have. */
final readonly class FieldSpec
{
    /** @param ?string $pattern a regular expression the whole trimmed value must match (without delimiters) */
    public function __construct(public string $name, public bool $secret = false, public bool $required = true, public ?string $pattern = null, public int $maxLength = 512)
    {
    }

    public function check(string $value): string
    {
        $cleaned = trim($value);
        if ($cleaned === '') {
            throw new InvalidIntegration("{$this->name} is empty", $this->name);
        }
        if (mb_strlen($cleaned) > $this->maxLength || preg_match('/[\x00-\x1f]/', $cleaned) === 1) {
            throw new InvalidIntegration("{$this->name} is not a valid value", $this->name);
        }
        if ($this->pattern !== null && preg_match('~^(?:'.$this->pattern.')$~D', $cleaned) !== 1) {
            throw new InvalidIntegration("{$this->name} has an unexpected format", $this->name);
        }

        return $cleaned;
    }
}
