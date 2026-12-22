<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

use Gnango\Kernel\Error\InvalidValue;

/** What an owner types about how they are paid: PayPal, bank account, company number. Checked here, never trusted. */
final class PaymentDetails
{
    /** A PayPal.me link or the PayPal account's email: where customers send the money. */
    public static function paypal(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^[^@\s]{1,64}@[^@\s]{1,200}\.[A-Za-z]{2,}$/', $value) === 1) {
            return strtolower($value);
        }
        $parts = parse_url($value);
        if (strlen($value) <= 200 && is_array($parts) && ($parts['scheme'] ?? '') === 'https' && in_array(strtolower($parts['host'] ?? ''), ['paypal.me', 'www.paypal.me', 'paypal.com', 'www.paypal.com'], true)) {
            return $value;
        }

        throw new InvalidValue('give a PayPal.me link or your PayPal email', 'paypal');
    }

    /**
     * The shop's bank account: holder, IBAN (checked) or local account number (RIB), optional BIC and bank name.
     *
     * @return array{holder: string, account: string, bic?: string, name?: string}
     */
    public static function bank(string $holder, string $account, ?string $bic = null, ?string $name = null): array
    {
        $holder = trim((string) preg_replace('/\s+/', ' ', $holder));
        if (mb_strlen($holder) < 2 || mb_strlen($holder) > 80) {
            throw new InvalidValue("the account holder's name is required", 'bank');
        }
        $compact = strtoupper((string) preg_replace('/[\s-]/', '', $account));
        if (preg_match('/^[A-Z0-9]{8,34}$/', $compact) !== 1) {
            throw new InvalidValue('the account number has 8 to 34 letters and digits', 'bank');
        }
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $compact) === 1 && !self::ibanOk($compact)) {
            throw new InvalidValue('this IBAN is not valid: check its digits', 'bank');
        }
        $out = ['holder' => $holder, 'account' => $compact];
        if ($bic !== null && trim($bic) !== '') {
            $code = strtoupper(trim($bic));
            if (preg_match('/^[A-Z0-9]{8}([A-Z0-9]{3})?$/', $code) !== 1) {
                throw new InvalidValue('the BIC has 8 or 11 characters', 'bank');
            }
            $out['bic'] = $code;
        }
        if ($name !== null && trim($name) !== '') {
            $out['name'] = mb_substr(trim((string) preg_replace('/\s+/', ' ', $name)), 0, 80);
        }

        return $out;
    }

    /** ISO 7064 mod 97, computed piece by piece (the number has up to 70 digits). */
    private static function ibanOk(string $compact): bool
    {
        $digits = '';
        foreach (str_split(substr($compact, 4).substr($compact, 0, 4)) as $c) {
            $digits .= ctype_digit($c) ? $c : (string) (ord($c) - 55);
        }
        $rest = 0;
        foreach (str_split($digits, 7) as $chunk) {
            $rest = (int) ($rest.$chunk) % 97;
        }

        return $rest === 1;
    }

    /** A French SIRET: 14 digits (spaces allowed) passing the Luhn check; La Poste's SIREN 356000000 has its own rule. */
    public static function siret(string $value): string
    {
        $digits = (string) preg_replace('/[\s.]/', '', $value);
        if (preg_match('/^\d{14}$/', $digits) !== 1) {
            throw new InvalidValue('a SIRET has 14 digits', 'siret');
        }
        $total = 0;
        $sum = 0;
        foreach (str_split($digits) as $i => $char) {
            $d = (int) $char;
            $sum += $d;
            $total += $i % 2 === 0 ? ($d * 2 > 9 ? $d * 2 - 9 : $d * 2) : $d;
        }
        $valid = str_starts_with($digits, '356000000') ? $sum % 5 === 0 : $total % 10 === 0;
        if (!$valid) {
            throw new InvalidValue('this SIRET is not valid: check the digits', 'siret');
        }

        return $digits;
    }
}
