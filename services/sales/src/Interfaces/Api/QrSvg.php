<?php

declare(strict_types=1);

namespace Gnango\Sales\Interfaces\Api;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/** A QR code as SVG: error correction M, 8 pixels a module, 2 modules of margin. */
final class QrSvg
{
    private const BORDER = 2;
    private const SCALE = 8;

    public static function of(string $content): string
    {
        $matrix = Encoder::encode($content, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $size = $matrix->getWidth() + 2 * self::BORDER;
        $path = '';
        for ($y = 0; $y < $matrix->getHeight(); ++$y) {
            for ($x = 0; $x < $matrix->getWidth(); ++$x) {
                if ($matrix->get($x, $y) === 1) {
                    $path .= sprintf('M%d %dh1v1h-1z', $x + self::BORDER, $y + self::BORDER);
                }
            }
        }

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%1$d" height="%1$d" viewBox="0 0 %2$d %2$d" shape-rendering="crispEdges"><rect width="%2$d" height="%2$d" fill="#fff"/><path d="%3$s" fill="#000"/></svg>',
            $size * self::SCALE,
            $size,
            $path,
        );
    }
}
