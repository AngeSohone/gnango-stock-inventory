<?php

declare(strict_types=1);

namespace Gnango\Catalog\Interfaces\Api;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/** QR code images for shelf and product labels (presentation only: the domain stores the content). */
final class QrImage
{
    private const BORDER = 4; // modules of quiet zone, as the QR standard asks

    /** @return list<list<bool>> */
    private static function modules(string $content): array
    {
        $matrix = Encoder::encode($content, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $rows = [];
        for ($y = 0; $y < $matrix->getHeight(); ++$y) {
            $row = [];
            for ($x = 0; $x < $matrix->getWidth(); ++$x) {
                $row[] = $matrix->get($x, $y) === 1;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    public static function svg(string $content, int $scale): string
    {
        $rows = self::modules($content);
        $size = count($rows) + 2 * self::BORDER;
        $path = '';
        foreach ($rows as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $path .= sprintf('M%d %dh1v1h-1z', $x + self::BORDER, $y + self::BORDER);
                }
            }
        }
        $pixels = $size * $scale;

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%1$d" height="%1$d" viewBox="0 0 %2$d %2$d" shape-rendering="crispEdges"><rect width="%2$d" height="%2$d" fill="#fff"/><path d="%3$s" fill="#000"/></svg>',
            $pixels,
            $size,
            $path,
        );
    }

    public static function png(string $content, int $scale): string
    {
        $rows = self::modules($content);
        $pixels = max(1, (count($rows) + 2 * self::BORDER) * $scale);
        $image = imagecreate($pixels, $pixels);
        imagecolorallocate($image, 255, 255, 255);
        $black = (int) imagecolorallocate($image, 0, 0, 0);
        foreach ($rows as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $left = ($x + self::BORDER) * $scale;
                    $top = ($y + self::BORDER) * $scale;
                    imagefilledrectangle($image, $left, $top, $left + $scale - 1, $top + $scale - 1, $black);
                }
            }
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
