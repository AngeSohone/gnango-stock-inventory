<?php

declare(strict_types=1);

namespace Gnango\Account\Infrastructure\Mail;

/** The e-mails, in French and English: plain text and a table-based HTML with inline styles, so mail clients render them alike. */
final class MailTemplates
{
    private const ROLES = [
        'fr' => ['owner' => 'propriétaire', 'manager' => 'gérant', 'vendor' => 'vendeur', 'seller' => 'vendeur', 'delivery' => 'livreur'],
        'en' => ['owner' => 'owner', 'manager' => 'manager', 'vendor' => 'seller', 'seller' => 'seller', 'delivery' => 'delivery person'],
    ];
    private const INVITATION = [
        'fr' => [
            'subject' => 'Vous êtes invité(e) à rejoindre {shop} sur Gnango',
            'title' => 'Rejoignez {shop}',
            'body' => 'Vous êtes invité(e) à rejoindre la boutique {shop} sur Gnango en tant que {role}.',
            'cta' => "Accepter l'invitation",
            'expires' => 'Ce lien est valable {days} jours et ne peut servir qu\'une fois.',
            'ignore' => "Vous n'attendiez pas cet e-mail ? Ignorez-le : rien ne se passera.",
            'fallback' => 'Le bouton ne s\'affiche pas ? Copiez ce lien dans votre navigateur :',
            'login' => 'Votre compte Gnango a été créé. Connectez-vous avec {email} et ce mot de passe temporaire :',
            'change' => 'Il vous sera demandé de le changer à la première connexion. Ne le partagez pas.',
        ],
        'en' => [
            'subject' => 'You are invited to join {shop} on Gnango',
            'title' => 'Join {shop}',
            'body' => 'You are invited to join the shop {shop} on Gnango as {role}.',
            'cta' => 'Accept the invitation',
            'expires' => 'This link is valid for {days} days and can be used once.',
            'ignore' => 'Not expecting this email? Ignore it: nothing will happen.',
            'fallback' => 'The button does not show? Copy this link into your browser:',
            'login' => 'Your Gnango account has been created. Sign in with {email} and this temporary password:',
            'change' => 'You will be asked to change it the first time you sign in. Do not share it.',
        ],
    ];
    private const PAYOUT = [
        'fr' => [
            'subject' => "Confirmez le compte d'encaissement de {shop}",
            'title' => "Confirmez votre compte d'encaissement",
            'body' => "Un compte d'encaissement ({provider}, {hint}) vient d'être enregistré pour la boutique {shop}. Les paiements en ligne restent coupés tant que vous ne l'avez pas confirmé.",
            'cta' => 'Confirmer ce compte',
            'expires' => 'Ce lien est valable 24 heures et ne peut servir qu\'une fois.',
            'ignore' => 'Ce n\'est pas vous ? Ignorez cet e-mail : le compte ne sera pas activé. Pensez à changer votre mot de passe.',
            'fallback' => 'Le bouton ne s\'affiche pas ? Copiez ce lien dans votre navigateur :',
        ],
        'en' => [
            'subject' => 'Confirm the payout account of {shop}',
            'title' => 'Confirm your payout account',
            'body' => 'A payout account ({provider}, {hint}) was just saved for the shop {shop}. Online payments stay off until you confirm it.',
            'cta' => 'Confirm this account',
            'expires' => 'This link is valid for 24 hours and can be used once.',
            'ignore' => 'Not you? Ignore this email: the account will not be activated. Consider changing your password.',
            'fallback' => 'The button does not show? Copy this link into your browser:',
        ],
    ];
    private const INK = '#1B1F1D';
    private const MUTED = '#5D6762';
    private const LINE = '#DDE3E0';
    private const CANVAS = '#F6F8F7';
    private const BRAND = '#74c69d';
    private const BRAND_SOFT = '#e3f6ea';
    private const FONT = '-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif';

    /** @return array{string, string, string} subject, text and HTML */
    public static function invitation(string $shopName, string $role, string $link, string $language, int $days, string $email = '', ?string $temporaryPassword = null): array
    {
        $lang = isset(self::INVITATION[$language]) ? $language : 'fr';
        $t = self::INVITATION[$lang];
        $fields = ['{shop}' => $shopName, '{role}' => self::ROLES[$lang][$role] ?? $role, '{days}' => (string) $days, '{email}' => $email];
        $subject = strtr($t['subject'], $fields);
        $title = strtr($t['title'], $fields);
        $body = strtr($t['body'], $fields);
        $expires = strtr($t['expires'], $fields);
        $login = strtr($t['login'], $fields);
        $textLogin = $temporaryPassword !== null ? "{$login}\n{$temporaryPassword}\n{$t['change']}\n\n" : '';
        $text = "{$body}\n\n{$textLogin}{$t['cta']}: {$link}\n\n{$expires}\n{$t['ignore']}\n";
        $credentials = '';
        if ($temporaryPassword !== null) {
            $credentials = self::row('padding:0 32px 8px;font:14px/1.6 '.self::FONT.';color:'.self::MUTED, self::e($login))
                .'<tr><td style=\'padding:0 32px 8px\'><table role=\'presentation\' cellpadding=\'0\' cellspacing=\'0\' width=\'100%\'><tr><td align=\'center\' style=\'background:'.self::BRAND_SOFT.';border:1px dashed '.self::BRAND.';border-radius:10px;padding:14px 16px;font:600 20px/1.2 SFMono-Regular,Menlo,Consolas,monospace;letter-spacing:1px;color:'.self::INK.'\'>'.self::e($temporaryPassword).'</td></tr></table></td></tr>'
                .self::row('padding:0 32px 20px;font:12px/1.5 '.self::FONT.';color:'.self::MUTED, self::e($t['change']));
        }

        return [$subject, $text, self::page($title, $body, $t['cta'], $link, $expires, $t['fallback'], $t['ignore'], $credentials, true)];
    }

    /** @return array{string, string, string} subject, text and HTML */
    public static function payoutConfirmation(string $shopName, string $provider, string $hint, string $link, string $language): array
    {
        $t = self::PAYOUT[isset(self::PAYOUT[$language]) ? $language : 'fr'];
        $fields = ['{shop}' => $shopName, '{provider}' => $provider === 'spi' ? 'SPI' : 'Stripe', '{hint}' => $hint];
        $subject = strtr($t['subject'], $fields);
        $body = strtr($t['body'], $fields);
        $text = "{$body}\n\n{$t['cta']}: {$link}\n\n{$t['expires']}\n{$t['ignore']}\n";

        return [$subject, $text, self::page($t['title'], $body, $t['cta'], $link, $t['expires'], $t['fallback'], $t['ignore'], '', false)];
    }

    private static function page(string $title, string $body, string $cta, string $link, string $expires, string $fallback, string $ignore, string $extra, bool $preheader): string
    {
        $font = self::FONT;
        $hidden = $preheader ? "<div style='display:none;max-height:0;overflow:hidden;opacity:0'>".self::e($body).'</div>' : '';

        return "<!doctype html><html><body style='margin:0;padding:0;background:".self::CANVAS."'>{$hidden}"
            ."<table role='presentation' width='100%' cellpadding='0' cellspacing='0' style='background:".self::CANVAS.";padding:24px 12px'><tr><td align='center'>"
            ."<table role='presentation' width='560' cellpadding='0' cellspacing='0' style='max-width:560px;width:100%;background:#fff;border:1px solid ".self::LINE.";border-radius:16px;overflow:hidden'>"
            ."<tr><td style='background:".self::INK.";padding:22px 32px;font:700 22px/1 {$font};color:".self::BRAND.";letter-spacing:.5px'>Gnango</td></tr>"
            .self::row("padding:28px 32px 8px;font:700 22px/1.3 {$font};color:".self::INK, self::e($title))
            .self::row("padding:0 32px 20px;font:15px/1.6 {$font};color:".self::INK, self::e($body))
            .$extra
            ."<tr><td align='left' style='padding:4px 32px 24px'><a href='".self::e($link)."' style='display:inline-block;background:".self::BRAND.';color:'.self::INK.";font:700 15px/1 {$font};text-decoration:none;padding:14px 26px;border-radius:10px'>".self::e($cta).'</a></td></tr>'
            .self::row("padding:0 32px 8px;font:13px/1.6 {$font};color:".self::MUTED, self::e($expires))
            .self::row("padding:0 32px 24px;font:12px/1.6 {$font};color:".self::MUTED, self::e($fallback)."<br><a href='".self::e($link)."' style='color:".self::MUTED.";word-break:break-all'>".self::e($link).'</a>')
            .self::row('border-top:1px solid '.self::LINE.";padding:16px 32px;font:12px/1.6 {$font};color:".self::MUTED, self::e($ignore))
            ."</table><div style='font:11px/1.6 {$font};color:".self::MUTED.";padding:14px'>Gnango · gnango.com</div></td></tr></table></body></html>";
    }

    private static function row(string $style, string $html): string
    {
        return "<tr><td style='{$style}'>{$html}</td></tr>";
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
