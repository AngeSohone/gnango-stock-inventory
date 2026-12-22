<?php

declare(strict_types=1);

namespace Gnango\Catalog\Domain;

/** What the QR code stuck on the item holds: a supplier code, a URL or any text up to 512 characters. */
final readonly class QrCode
{
    public string $value;

    public function __construct(string $value)
    {
        $code = trim($value);
        if ($code === '' || mb_strlen($code) > 512) {
            throw new CatalogError('QR code content must be 1 to 512 characters', 'INVALID_QR_CODE', 'qr_code');
        }
        if (preg_match('/[\x00-\x1f]/', $code) === 1) {
            throw new CatalogError('QR code content cannot contain control characters', 'INVALID_QR_CODE', 'qr_code');
        }
        $this->value = $code;
    }
}
