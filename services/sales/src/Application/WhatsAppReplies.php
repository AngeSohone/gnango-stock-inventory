<?php

declare(strict_types=1);

namespace Gnango\Sales\Application;

/** What Meta's webhook says: signature, and the customers' answers (yes / no to the opt-in button, STOP in free text). */
final class WhatsAppReplies
{
    /** The quick-reply button ids of the opt-in message. */
    public const YES = 'OPTIN_YES';
    public const NO = 'OPTIN_NO';

    private const STOP_WORDS = ['stop', 'arret', 'arrêt', 'arrêter', 'arreter', 'désabonner', 'desabonner', 'unsubscribe'];

    /** `X-Hub-Signature-256: sha256=<hex hmac of the raw body with the app secret>`. */
    public static function verify(string $payload, string $header, string $appSecret): bool
    {
        $given = strtolower(trim(str_starts_with(trim($header), 'sha256=') ? substr(trim($header), 7) : trim($header)));

        return $given !== '' && $appSecret !== '' && hash_equals(hash_hmac('sha256', $payload, $appSecret), $given);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<array{phone: string, answer: string, customer_id: ?string}>
     */
    public static function parse(array $body): array
    {
        $out = [];
        foreach (self::list($body['entry'] ?? null) as $entry) {
            foreach (self::list($entry['changes'] ?? null) as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                foreach (self::list($value['messages'] ?? null) as $message) {
                    $phone = (string) ($message['from'] ?? '');
                    if ($phone === '') {
                        continue;
                    }
                    $type = $message['type'] ?? null;
                    if ($type === 'button') {
                        $button = is_array($message['button'] ?? null) ? $message['button'] : [];
                        [$answer, , $id] = array_pad(explode(':', (string) ($button['payload'] ?? ''), 2), 3, '');
                        if (in_array($answer, [self::YES, self::NO], true)) {
                            $out[] = ['phone' => '+'.$phone, 'answer' => $answer === self::YES ? 'yes' : 'no', 'customer_id' => $id === '' ? null : $id];
                        }
                    } elseif ($type === 'text') {
                        $text = is_array($message['text'] ?? null) ? $message['text'] : [];
                        if (in_array(mb_strtolower(trim((string) ($text['body'] ?? ''))), self::STOP_WORDS, true)) {
                            $out[] = ['phone' => '+'.$phone, 'answer' => 'stop', 'customer_id' => null];
                        }
                    }
                }
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
