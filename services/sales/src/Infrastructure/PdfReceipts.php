<?php

declare(strict_types=1);

namespace Gnango\Sales\Infrastructure;

use Gnango\Kernel\Money\Money;
use Gnango\Sales\Application\ReceiptRenderer;
use Gnango\Sales\Domain\Channel;
use Gnango\Sales\Domain\Phone;
use Gnango\Sales\Domain\Sale;
use Gnango\Sales\Domain\ShopProfile;

/** Receipts as PDF (A5 portrait), in French: the language of the launch markets. Core fonts only, so text is folded to Latin-1 (no font files). */
final class PdfReceipts implements ReceiptRenderer
{
    private const CHANNELS = [
        'store' => 'En boutique', 'facebook' => 'Facebook', 'instagram' => 'Instagram', 'whatsapp' => 'WhatsApp', 'tiktok' => 'TikTok', 'web' => 'Lien de paiement', 'other' => 'Autre',
    ];
    private const METHODS = ['spi' => 'Paiement instantane (SPI)', 'card' => 'Carte bancaire', 'cash' => 'Especes', 'mobile_money' => 'Mobile money'];
    private const SYMBOL = ['XOF' => 'F CFA', 'EUR' => 'EUR', 'USD' => 'USD'];
    private const TIMEZONES = [
        'CI' => 'Africa/Abidjan', 'SN' => 'Africa/Dakar', 'ML' => 'Africa/Bamako', 'BF' => 'Africa/Ouagadougou', 'TG' => 'Africa/Lome', 'BJ' => 'Africa/Porto-Novo',
        'NE' => 'Africa/Niamey', 'GW' => 'Africa/Bissau', 'FR' => 'Europe/Paris', 'BE' => 'Europe/Brussels',
    ];

    public function pdf(Sale $sale, ShopProfile $shop): string
    {
        $paidAt = $sale->paidAt->setTimezone(new \DateTimeZone(self::TIMEZONES[$shop->country ?? ''] ?? 'UTC'));
        $doc = new \FPDF('P', 'mm', [148, 210]); // A5
        $doc->SetTitle(self::latin1("Recu {$sale->receiptNumber}"));
        $doc->SetAuthor(self::latin1($shop->name !== '' ? $shop->name : 'Gnango'));
        $doc->SetMargins(12, 12, 12);
        $doc->SetAutoPageBreak(true, 12);
        $doc->AddPage();
        $width = 148 - 24.0;

        $doc->SetFont('Helvetica', 'B', 15);
        $doc->Cell($width, 8, self::latin1($shop->name !== '' ? $shop->name : 'Boutique'), 0, 1);
        $doc->SetFont('Helvetica', '', 9);
        $doc->SetTextColor(90, 90, 90);
        $doc->Cell($width, 5, self::latin1("Recu n° {$sale->receiptNumber}"), 0, 1);
        $doc->Cell($width, 5, self::latin1("Commande {$sale->orderNumber} - ".$paidAt->format('d/m/Y H:i')), 0, 1);
        $doc->Ln(3);

        $doc->SetTextColor(0, 0, 0);
        $rows = [
            ['Client', $sale->buyer->name],
            ['Telephone', Phone::mask($sale->buyer->phone)],
            ['Canal', self::CHANNELS[$sale->channel->value]],
        ];
        if ($sale->buyer->socialHandle !== null && !in_array($sale->channel, [Channel::STORE, Channel::WEB, Channel::OTHER], true)) {
            $rows[] = ['Compte', $sale->buyer->socialHandle];
        }
        $rows[] = ['Paiement', self::METHODS[$sale->paymentMethod->value] ?? $sale->paymentMethod->value];
        foreach ($rows as [$label, $value]) {
            $doc->SetFont('Helvetica', '', 9);
            $doc->Cell(28, 5, self::latin1($label));
            $doc->SetFont('Helvetica', 'B', 9);
            $doc->Cell($width - 28, 5, mb_substr(self::latin1($value), 0, 70), 0, 1);
        }
        $doc->Ln(4);

        $doc->SetFont('Helvetica', 'B', 9);
        $doc->SetFillColor(240, 242, 240);
        $doc->Cell($width * 0.52, 7, 'Article', 0, 0, 'L', true);
        $doc->Cell($width * 0.1, 7, 'Qte', 0, 0, 'R', true);
        $doc->Cell($width * 0.19, 7, 'Prix', 0, 0, 'R', true);
        $doc->Cell($width * 0.19, 7, 'Total', 0, 1, 'R', true);
        $doc->SetFont('Helvetica', '', 9);
        foreach ($sale->lines as $line) {
            $doc->Cell($width * 0.52, 6, mb_substr(self::latin1($line->label), 0, 40));
            $doc->Cell($width * 0.1, 6, (string) $line->quantity, 0, 0, 'R');
            $doc->Cell($width * 0.19, 6, self::latin1(self::money($line->unitPrice)), 0, 0, 'R');
            $doc->Cell($width * 0.19, 6, self::latin1(self::money($line->total())), 0, 1, 'R');
        }
        if ($sale->deliveryFee !== null) {
            $doc->Cell($width * 0.81, 6, 'Livraison');
            $doc->Cell($width * 0.19, 6, self::latin1(self::money($sale->deliveryFee)), 0, 1, 'R');
        }
        $doc->Ln(1);
        $doc->Line(12, $doc->GetY(), 12 + $width, $doc->GetY());
        $doc->Ln(2);
        $doc->SetFont('Helvetica', 'B', 12);
        $doc->Cell($width * 0.6, 8, 'Total paye');
        $doc->Cell($width * 0.4, 8, self::latin1(self::money($sale->total)), 0, 1, 'R');
        if ($sale->tax()->amount !== 0) {
            $doc->SetFont('Helvetica', '', 9);
            $doc->Cell($width * 0.6, 6, 'dont TVA');
            $doc->Cell($width * 0.4, 6, self::latin1(self::money($sale->tax())), 0, 1, 'R');
        }

        $doc->Ln(6);
        $doc->SetFont('Helvetica', '', 8);
        $doc->SetTextColor(110, 110, 110);
        $doc->MultiCell($width, 4, self::latin1('Merci pour votre achat. Conservez ce recu : il vous sera demande pour tout retour ou echange.'));
        $doc->Cell($width, 5, 'Gnango', 0, 0, 'C');

        return $doc->Output('S');
    }

    public static function latin1(string $text): string
    {
        $text = strtr($text, ["\u{2019}" => "'", "\u{2022}" => '*', "\u{202f}" => ' ', "\u{00a0}" => ' ']);
        if (function_exists('iconv')) {
            $folded = iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $text);
            if ($folded !== false) {
                return $folded;
            }
        }

        return mb_convert_encoding($text, 'ISO-8859-1', 'UTF-8');
    }

    public static function money(Money $m): string
    {
        $exponent = $m->currency->exponent();
        $abs = abs($m->amount);
        $units = $exponent > 0 ? intdiv($abs, 10 ** $exponent) : $abs;
        $text = number_format($units, 0, '', ' ');
        if ($exponent > 0) {
            $text .= ','.str_pad((string) ($abs % (10 ** $exponent)), $exponent, '0', STR_PAD_LEFT);
        }

        return ($m->amount < 0 ? '-' : '').$text.' '.self::SYMBOL[$m->currency->value];
    }
}
