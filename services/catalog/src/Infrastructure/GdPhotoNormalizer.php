<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Gnango\Catalog\Application\PhotoNormalizer;
use Gnango\Catalog\Domain\CatalogError;

/**
 * Decodes a JPEG, PNG, WebP or GIF, honours the EXIF orientation, drops every metadata block (re-encoding does), flattens
 * transparency on white, fits the picture in 1600 px and saves a progressive JPEG.
 */
final class GdPhotoNormalizer implements PhotoNormalizer
{
    private const MAX_SIDE = 1600; // Meta and TikTok accept >= 500 px; more only costs bandwidth
    private const MAX_PIXELS = 50_000_000; // refuse decompression bombs

    public function normalize(string $data): string
    {
        $info = @getimagesizefromstring($data);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            throw new CatalogError('use a JPEG, PNG or WebP photo', 'INVALID_IMAGE');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new CatalogError('this photo has too many pixels', 'INVALID_IMAGE');
        }
        $source = @imagecreatefromstring($data);
        if ($source === false) {
            throw new CatalogError('this file is not a readable photo', 'INVALID_IMAGE');
        }
        $source = $this->oriented($source, $info[2] === IMAGETYPE_JPEG ? $this->orientation($data) : 1);
        [$width, $height] = [imagesx($source), imagesy($source)];
        $ratio = min(1.0, self::MAX_SIDE / max($width, $height));
        [$w, $h] = [max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio))];

        $flat = imagecreatetruecolor($w, $h);
        imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
        imagecopyresampled($flat, $source, 0, 0, 0, 0, $w, $h, $width, $height);
        imageinterlace($flat, true);
        ob_start();
        imagejpeg($flat, null, 85);

        return (string) ob_get_clean();
    }

    private function orientation(string $jpeg): int
    {
        if (!function_exists('exif_read_data')) {
            return 1;
        }
        $stream = fopen('php://memory', 'r+');
        if ($stream === false) {
            return 1;
        }
        fwrite($stream, $jpeg);
        rewind($stream);
        $exif = @exif_read_data($stream);
        fclose($stream);

        return is_array($exif) && is_int($exif['Orientation'] ?? null) ? $exif['Orientation'] : 1;
    }

    private function oriented(\GdImage $image, int $orientation): \GdImage
    {
        $turned = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };

        return $turned === false ? $image : $turned;
    }
}
