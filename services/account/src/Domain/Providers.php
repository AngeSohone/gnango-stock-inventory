<?php

declare(strict_types=1);

namespace Gnango\Account\Domain;

/** The settings each provider needs, with their formats. */
final class Providers
{
    private const HTTPS_URL = 'https://[A-Za-z0-9.-]+(:\d+)?(/[^\s]*)?';
    private const DIGITS = '\d{5,25}';
    private const TOKEN = '[A-Za-z0-9._~+/=:-]{8,512}';

    /** @return list<FieldSpec> */
    public static function fields(Provider $provider): array
    {
        return match ($provider) {
            Provider::STRIPE => [
                new FieldSpec('publishable_key', pattern: 'pk_(test|live)_[A-Za-z0-9]{10,}'),
                new FieldSpec('secret_key', secret: true, pattern: '(sk|rk)_(test|live)_[A-Za-z0-9]{10,}'),
                new FieldSpec('webhook_secret', secret: true, pattern: 'whsec_[A-Za-z0-9]{10,}'),
                new FieldSpec('connect_client_id', required: false, pattern: 'ca_[A-Za-z0-9]{10,}'),
            ],
            Provider::SPI => [
                new FieldSpec('participant_name', maxLength: 120),
                new FieldSpec('api_base_url', pattern: self::HTTPS_URL),
                new FieldSpec('client_id', maxLength: 200),
                new FieldSpec('client_secret', secret: true),
                new FieldSpec('merchant_id', maxLength: 120),
                new FieldSpec('webhook_secret', secret: true),
                new FieldSpec('countries', pattern: '[A-Z]{2}(,[A-Z]{2})*'),
            ],
            Provider::META => [
                new FieldSpec('app_id', pattern: self::DIGITS),
                new FieldSpec('app_secret', secret: true, pattern: '[a-f0-9]{32}'),
                new FieldSpec('graph_api_version', pattern: 'v\d{1,2}\.0'),
                new FieldSpec('webhook_verify_token', secret: true, pattern: self::TOKEN),
            ],
            Provider::WHATSAPP => [
                new FieldSpec('business_account_id', pattern: self::DIGITS),
                new FieldSpec('phone_number_id', pattern: self::DIGITS),
                new FieldSpec('access_token', secret: true, pattern: self::TOKEN),
                new FieldSpec('app_secret', secret: true, pattern: '[a-f0-9]{32}'),
                new FieldSpec('webhook_verify_token', secret: true, pattern: self::TOKEN),
            ],
            Provider::TIKTOK_SHOP => [
                new FieldSpec('app_key', pattern: '[A-Za-z0-9]{6,64}'),
                new FieldSpec('app_secret', secret: true, pattern: '[A-Za-z0-9]{16,128}'),
                new FieldSpec('service_id', required: false, pattern: '\d{5,30}'),
                new FieldSpec('api_base_url', pattern: self::HTTPS_URL),
            ],
        };
    }

    public static function field(Provider $provider, string $name): FieldSpec
    {
        foreach (self::fields($provider) as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        throw new InvalidIntegration("unknown field '{$name}' for {$provider->value}", $name);
    }

    /** Validates a plaintext value (format and cross rules) and returns it cleaned. */
    public static function check(Provider $provider, string $name, string $value, IntegrationEnvironment $environment): string
    {
        $cleaned = self::field($provider, $name)->check($value);
        if ($provider === Provider::STRIPE && ($name === 'publishable_key' || $name === 'secret_key')) {
            $live = str_contains($cleaned, '_live_');
            if ($live !== ($environment === IntegrationEnvironment::PRODUCTION)) {
                throw new InvalidIntegration("{$name} is a ".($live ? 'live' : 'test')." key but the environment is {$environment->value}", $name);
            }
        }
        if ($provider === Provider::SPI && $name === 'countries' && array_diff(explode(',', $cleaned), Markets::uemoa()) !== []) {
            $allowed = Markets::uemoa();
            sort($allowed);
            throw new InvalidIntegration('SPI only covers '.implode(', ', $allowed), $name);
        }

        return $cleaned;
    }

    /** What the console may show of a secret: a known prefix (`sk_test_`) and the last 4 characters. */
    public static function mask(string $value): string
    {
        $prefix = preg_match('/^[a-z]{2,6}_((test|live)_)?/', $value, $m) === 1 ? $m[0] : '';
        $tail = strlen($value) >= 12 ? substr($value, -4) : '';

        return $prefix.'…'.$tail;
    }
}
