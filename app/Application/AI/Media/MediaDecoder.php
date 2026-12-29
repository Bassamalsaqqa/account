<?php

declare(strict_types=1);

namespace App\Application\AI\Media;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

final class MediaDecoder
{
    public static function purpose(string $mime): string
    {
        return match ($mime) {
            'image/jpeg','image/png' => 'vision',
            'audio/mp4','audio/ogg' => 'audio',
            default => throw new MediaUnavailable,
        };
    }

    public static function supported(string $purpose): bool
    {
        return $purpose === 'vision'
            ? extension_loaded('gd') && extension_loaded('exif')
            : is_string(config('assistant_media.decoder')) && function_exists('proc_open')
                && (new ExecutableFinder)->find(config('assistant_media.decoder')) !== null;
    }

    public static function decode(string $mime, #[\SensitiveParameter] string $raw): string
    {
        try {
            $clean = self::purpose($mime) === 'vision' ? self::image($mime, $raw) : self::audio($mime, $raw);
            MediaUnavailable::check($clean !== '' && strlen($clean) <= 2097152);

            return $clean;
        } catch (Throwable) {
            throw new MediaUnavailable;
        }
    }

    private static function image(string $mime, #[\SensitiveParameter] string $raw): string
    {
        $info = @getimagesizefromstring($raw);
        MediaUnavailable::check($info && $info['mime'] === $mime && min($info[0], $info[1]) > 0
            && max($info[0], $info[1]) <= 4096 && $info[0] * $info[1] <= 8000000);
        $orientation = 1;
        if ($mime === 'image/jpeg') {
            MediaUnavailable::check(str_ends_with($raw, "\xff\xd9"));
            if (str_contains($raw, "Exif\0\0")) {
                $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($raw));
                MediaUnavailable::check(is_array($exif));
                $orientation = $exif['Orientation'] ?? 1;
            }
        } else {
            MediaUnavailable::check(! str_contains($raw, 'acTL') && ! str_contains($raw, 'eXIf')
                && str_ends_with($raw, "IEND\xaeB\x60\x82"));
        }
        $image = @imagecreatefromstring($raw);
        MediaUnavailable::check($image !== false);
        $degrees = match ($orientation) {
            1 => 0, 3 => 180, 6 => -90, 8 => 90,
            default => throw new MediaUnavailable,
        };
        if ($degrees !== 0) {
            $image = imagerotate($image, $degrees, 0);
        }
        ob_start();
        try {
            MediaUnavailable::check(imagejpeg($image, null, 88));

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private static function audio(string $mime, #[\SensitiveParameter] string $raw): string
    {
        $ogg = $mime === 'audio/ogg';
        MediaUnavailable::check($ogg ? str_starts_with($raw, 'OggS') : substr($raw, 4, 4) === 'ftyp');
        // Pipe-only, single stream, no metadata. Decode one extra second to reject, never truncate.
        $process = new Process([config('assistant_media.decoder'), '-v', 'error', '-cpucount', '1', '-filter_threads', '1', '-nostdin', '-xerror',
            '-max_alloc', '16777216', '-protocol_whitelist', 'pipe', '-max_streams', '1', '-threads', '1',
            '-f', $ogg ? 'ogg' : 'mov', '-i', 'pipe:0', '-map', '0:a:0', '-t', '31', '-fs', '992000', '-map_metadata', '-1',
            '-ac', '1', '-ar', '16000', '-f', 's16le', 'pipe:1'], input: $raw, timeout: 4);
        $process->run();
        $pcm = $process->getOutput();
        MediaUnavailable::check($process->isSuccessful() && $process->getErrorOutput() === ''
            && strlen($pcm) >= 3200 && strlen($pcm) <= 960000);

        return $pcm;
    }
}
