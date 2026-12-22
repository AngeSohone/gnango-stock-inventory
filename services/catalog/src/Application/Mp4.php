<?php

declare(strict_types=1);

namespace Gnango\Catalog\Application;

use Gnango\Catalog\Domain\CatalogError;

/** Reads the length of an MP4 or QuickTime file from its `moov/mvhd` box: no ffmpeg needed to refuse a clip that is too long. */
final class Mp4
{
    public static function duration(string $data): float
    {
        $top = [];
        foreach (self::boxes($data, 0, strlen($data)) as [$kind, $from, $to]) {
            $top[$kind] ??= [$from, $to];
        }
        if (!isset($top['ftyp'], $top['moov'])) {
            throw new CatalogError('this file is not a readable MP4 or MOV video', 'INVALID_VIDEO');
        }
        foreach (self::boxes($data, $top['moov'][0], $top['moov'][1]) as [$kind, $from, $to]) {
            if ($kind !== 'mvhd') {
                continue;
            }
            $version = ord($data[$from]);
            if ($version === 1 && $to - $from >= 32) {
                /** @var array{scale: int, hi: int, lo: int} $f */
                $f = unpack('Nscale/Nhi/Nlo', $data, $from + 20);
                [$scale, $duration] = [$f['scale'], $f['hi'] * 4294967296 + $f['lo']];
            } elseif ($version === 0 && $to - $from >= 20) {
                /** @var array{scale: int, duration: int} $f */
                $f = unpack('Nscale/Nduration', $data, $from + 12);
                [$scale, $duration] = [$f['scale'], $f['duration']];
            } else {
                break;
            }
            if ($scale > 0) {
                return $duration / $scale;
            }
        }

        throw new CatalogError('this file is not a readable MP4 or MOV video', 'INVALID_VIDEO');
    }

    /** @return \Generator<int, array{string, int, int}> (type, body start, body end) of each ISO-BMFF box */
    private static function boxes(string $data, int $start, int $end): \Generator
    {
        $pos = $start;
        while ($pos + 8 <= $end) {
            /** @var array{size: int, kind: string} $h */
            $h = unpack('Nsize/a4kind', $data, $pos);
            $size = $h['size'];
            $header = 8;
            if ($size === 1) {
                if ($pos + 16 > $end) {
                    return;
                }
                /** @var array{hi: int, lo: int} $big */
                $big = unpack('Nhi/Nlo', $data, $pos + 8);
                $size = $big['hi'] * 4294967296 + $big['lo'];
                $header = 16;
            } elseif ($size === 0) {
                $size = $end - $pos;
            }
            if ($size < $header || $pos + $size > $end) {
                return;
            }
            yield [$h['kind'], $pos + $header, $pos + $size];
            $pos += $size;
        }
    }
}
