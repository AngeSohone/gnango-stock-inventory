<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Kernel\Money\Money;
use Gnango\Sales\Domain\Order;
use Gnango\Sales\Domain\ShopProfile;

/** The text of the customer's emails: subject, plain text and HTML (no tracking pixel, no image). */
final class OrderEmails
{
    private const SYMBOLS = ['EUR' => '€', 'USD' => '$', 'XOF' => 'F CFA'];

    private const TEXTS = [
        'fr' => [
            'received_subject' => 'Merci pour votre commande {number} · {shop}',
            'received_title' => 'Merci pour votre commande !',
            'received_body' => "{shop} a bien reçu votre commande {number} et la prépare pour la livraison. Nous vous écrirons dès qu'elle sera expédiée, avec son numéro de suivi.",
            'shipped_subject' => 'Votre commande {number} est expédiée · {shop}',
            'shipped_title' => 'Votre commande est en route',
            'shipped_body' => '{shop} a confié votre commande {number} au transporteur.',
            'carrier' => 'Transporteur',
            'code' => 'Numéro de suivi',
            'follow' => 'Suivre mon colis',
            'items' => 'Votre commande',
            'total' => 'Total',
            'vat' => 'dont TVA',
            'delivery' => 'Livraison',
            'view' => 'Voir ma commande',
            'review_subject' => 'Que pensez-vous de votre achat ? · {shop}',
            'review_title' => 'Votre avis compte',
            'review_body' => 'Vous avez reçu votre commande {number} de chez {shop}. Prenez une minute pour noter ce que vous avez acheté : cela aide les autres clients et la boutique.',
            'review_cta' => 'Donner mon avis',
            'thanks' => 'Merci de votre confiance.',
            'footer' => 'Cet e-mail concerne votre commande chez {shop}. Répondez à {shop} pour toute question.',
        ],
        'en' => [
            'received_subject' => 'Thank you for your order {number} · {shop}',
            'received_title' => 'Thank you for your order!',
            'received_body' => '{shop} has received your order {number} and is preparing it for delivery. We will email you as soon as it ships, with its tracking number.',
            'shipped_subject' => 'Your order {number} has shipped · {shop}',
            'shipped_title' => 'Your order is on its way',
            'shipped_body' => '{shop} has handed your order {number} to the carrier.',
            'carrier' => 'Carrier',
            'code' => 'Tracking number',
            'follow' => 'Track my parcel',
            'items' => 'Your order',
            'total' => 'Total',
            'vat' => 'incl. VAT',
            'delivery' => 'Delivery',
            'view' => 'View my order',
            'review_subject' => 'How was your purchase? · {shop}',
            'review_title' => 'Your opinion matters',
            'review_body' => 'You received your order {number} from {shop}. Take a minute to rate what you bought: it helps other customers and the shop.',
            'review_cta' => 'Write my review',
            'thanks' => 'Thank you for your trust.',
            'footer' => 'This email is about your order with {shop}. Reply to {shop} with any question.',
        ],
    ];

    /** 12.9 EUR -> `12,90 €` (fr) or `€12.90` (en). */
    public static function money(Money $amount, string $lang): string
    {
        $value = number_format($amount->amount / (10 ** $amount->currency->exponent()), $amount->currency->exponent(), '.', '');
        $symbol = self::SYMBOLS[$amount->currency->value];
        if ($lang === 'fr') {
            return str_replace('.', ',', $value).' '.$symbol;
        }

        return in_array($symbol, ['€', '$'], true) ? $symbol.$value : $value.' '.$symbol;
    }

    /** @return array{0: string, 1: string, 2: string} subject, text and HTML of the `received` or `shipped` email */
    public static function render(string $kind, Order $order, ShopProfile $shop, string $statusUrl): array
    {
        $lang = array_key_exists($order->language, self::TEXTS) ? $order->language : 'fr';
        $t = self::TEXTS[$lang];
        $fields = ['{number}' => $order->number, '{shop}' => $shop->name];
        $title = $t["{$kind}_title"];
        $intro = strtr($t["{$kind}_body"], $fields);
        $subject = strtr($t["{$kind}_subject"], $fields);
        $greeting = $lang === 'fr' ? "Bonjour {$order->buyer->name}," : "Hello {$order->buyer->name},";

        $rows = $kind === 'shipped' ? [[$t['carrier'], (string) $order->carrier], [$t['code'], (string) $order->trackingCode]] : [];
        $link = $kind === 'shipped' && $order->trackingUrl !== null ? [$order->trackingUrl, $t['follow']] : [$statusUrl, $t['view']];
        $lines = array_map(static fn ($l): string => "{$l->quantity} × {$l->label}  ".self::money($l->total(), $lang), $order->lines);
        $summary = [[$t['items'], implode("\n", $lines)]];
        if ($order->deliveryFee !== null) {
            $summary[] = [$t['delivery'], self::money($order->deliveryFee, $lang)];
        }
        $summary[] = [$t['total'], self::money($order->total(), $lang)];
        if ($order->tax()->amount !== 0) {
            $summary[] = [$t['vat'], self::money($order->tax(), $lang)];
        }
        $address = $order->delivery === null ? '' : implode(', ', array_filter([$order->delivery->line, $order->delivery->city]));

        $text = [$greeting, '', $intro, ''];
        foreach ($rows as [$k, $v]) {
            $text[] = "{$k}: {$v}";
        }
        $text[] = '';
        foreach ($summary as [$k, $v]) {
            $text[] = str_contains($v, "\n") ? "{$k}:\n{$v}" : "{$k}: {$v}";
        }
        if ($address !== '') {
            array_push($text, '', "{$t['delivery']}: {$address}");
        }
        array_push($text, '', "{$link[1]}: {$link[0]}", '', $t['thanks'], '', strtr($t['footer'], $fields));

        $e = static fn (string $s): string => htmlspecialchars($s, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $cells = implode('', array_map(static fn (array $r): string => "<tr><td style='padding:4px 12px 4px 0;color:#555'>{$e($r[0])}</td><td><b>{$e($r[1])}</b></td></tr>", $rows));
        $items = implode('', array_map(static fn (string $x): string => "<div>{$e($x)}</div>", $lines));
        $sums = implode('', array_map(static fn (array $r): string => "<tr><td style='padding:2px 12px 2px 0;color:#555'>{$e($r[0])}</td><td>{$e($r[1])}</td></tr>", array_slice($summary, 1)));
        $body = "<div style='font-family:Arial,sans-serif;max-width:520px;margin:auto;color:#1f2933'>"
            ."<h2 style='margin:0 0 8px'>{$e($title)}</h2><p>{$e($greeting)}</p><p>{$e($intro)}</p>"
            .($cells !== '' ? "<table>{$cells}</table>" : '')
            ."<h3 style='margin:16px 0 4px'>{$e($t['items'])}</h3>{$items}<table style='margin-top:8px'>{$sums}</table>"
            .($address !== '' ? "<p><b>{$e($t['delivery'])}</b><br>{$e($address)}</p>" : '')
            ."<p><a href='{$e($link[0])}' style='background:#1f6f5c;color:#fff;padding:10px 16px;border-radius:6px;text-decoration:none'>{$e($link[1])}</a></p>"
            ."<p>{$e($t['thanks'])}</p><p style='color:#777;font-size:12px'>{$e(strtr($t['footer'], $fields))}</p></div>";

        return [$subject, implode("\n", $text), $body];
    }

    /**
     * @param list<string> $products
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function renderReviewInvitation(Order $order, ShopProfile $shop, array $products, string $reviewUrl): array
    {
        $lang = array_key_exists($order->language, self::TEXTS) ? $order->language : 'fr';
        $t = self::TEXTS[$lang];
        $fields = ['{number}' => $order->number, '{shop}' => $shop->name];
        $subject = strtr($t['review_subject'], $fields);
        $intro = strtr($t['review_body'], $fields);
        $greeting = $lang === 'fr' ? "Bonjour {$order->buyer->name}," : "Hello {$order->buyer->name},";
        $footer = strtr($t['footer'], $fields);
        $text = implode("\n", [$greeting, '', $intro, '', ...array_map(static fn (string $p): string => "• {$p}", $products), '', "{$t['review_cta']}: {$reviewUrl}", '', $t['thanks'], '', $footer]);
        $e = static fn (string $s): string => htmlspecialchars($s, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $items = implode('', array_map(static fn (string $p): string => "<li>{$e($p)}</li>", $products));
        $body = "<div style='font-family:Arial,sans-serif;max-width:520px;margin:auto;color:#1f2933'>"
            ."<h2 style='margin:0 0 8px'>{$e($t['review_title'])}</h2><p>{$e($greeting)}</p><p>{$e($intro)}</p><ul>{$items}</ul>"
            ."<p><a href='{$e($reviewUrl)}' style='background:#1f6f5c;color:#fff;padding:10px 16px;border-radius:6px;text-decoration:none'>{$e($t['review_cta'])}</a></p>"
            ."<p>{$e($t['thanks'])}</p><p style='color:#777;font-size:12px'>{$e($footer)}</p></div>";

        return [$subject, $text, $body];
    }
}
