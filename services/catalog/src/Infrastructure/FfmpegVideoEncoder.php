<?php

declare(strict_types=1);

namespace Gnango\Catalog\Infrastructure;

use Gnango\Catalog\Application\VideoEncoder;

/**
 * H.264 / AAC MP4, 720p at most, playable while downloading (`faststart`). Without ffmpeg (a dev machine) or if it fails, the
 * original is kept: the upload still works. The result is used only if it is smaller.
 */
final class FfmpegVideoEncoder implements VideoEncoder
{
    private const TIMEOUT = 120;

    public function __construct(private readonly ?string $binary = null)
    {
    }

    public function encode(string $data): string
    {
        $ffmpeg = $this->binary ?? $this->find();
        if ($ffmpeg === null) {
            return $data;
        }
        $dir = sys_get_temp_dir().'/gnango_'.bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700) && !is_dir($dir)) {
            return $data;
        }
        try {
            file_put_contents("$dir/in", $data);
            $command = [$ffmpeg, '-nostdin', '-y', '-v', 'error', '-i', "$dir/in", '-map', '0:v:0', '-map', '0:a:0?',
                '-vf', "scale=-2:'min(720,ih)'", '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '26', '-pix_fmt', 'yuv420p',
                '-c:a', 'aac', '-b:a', '96k', '-t', '15', '-movflags', '+faststart', "$dir/out.mp4"];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($process)) {
                return $data;
            }
            $deadline = time() + self::TIMEOUT;
            while (($status = proc_get_status($process))['running']) {
                if (time() > $deadline) {
                    proc_terminate($process, 9);
                    break;
                }
                usleep(100_000);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $exit = proc_close($process);
            $out = $exit === 0 && is_file("$dir/out.mp4") ? (string) file_get_contents("$dir/out.mp4") : '';

            return $out !== '' && strlen($out) < strlen($data) ? $out : $data;
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
        }
    }

    private function find(): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable("$directory/ffmpeg")) {
                return "$directory/ffmpeg";
            }
        }

        return null;
    }
}
