<?php

namespace App\Services\Documents;

use GdImage;
use Illuminate\Http\UploadedFile;

/** Gets one page of a bill ready for a reading service: upright, sharp enough for small print, and small enough to send. */
class InvoiceImage
{
    /** Small print in a full-page photo is lost below this; the services scale down anything larger themselves. */
    private const MAX_SIDE = 3072;

    /**
     * @param  int  $turn  Degrees to turn the picture clockwise so that its text is upright.
     * @param  int|null  $maxBytes  The largest file the service takes.
     * @return array{bytes: string, mime: string}
     */
    public static function prepare(UploadedFile $file, int $turn = 0, ?int $maxBytes = null): array
    {
        $raw = (string) file_get_contents($file->getRealPath());
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($raw) ?: (string) $file->getMimeType();
        if (self::isPdf($file)) {
            return ['bytes' => $raw, 'mime' => 'application/pdf'];
        }
        $asIs = ['bytes' => $raw, 'mime' => str_starts_with($mime, 'image/') ? $mime : 'image/jpeg'];
        $image = self::open($raw);
        if (! $image) {
            return $asIs;
        }

        // A phone often stores the picture sideways with a note on how to turn it.
        $orientation = $mime === 'image/jpeg' && function_exists('exif_read_data') ? (int) (@exif_read_data($file->getRealPath())['Orientation'] ?? 1) : 1;
        $turn += match ($orientation) {
            3 => 180, 6 => 90, 8 => 270, default => 0,
        };

        $quality = 90;
        $jpeg = self::jpeg($image, self::MAX_SIDE, $turn, $quality);
        for ($side = self::MAX_SIDE; $maxBytes && strlen($jpeg) > $maxBytes && $side > 1200;) {
            $side = (int) ($side * 0.85);
            $quality = max(70, $quality - 5);
            $jpeg = self::jpeg($image, $side, $turn, $quality);
        }

        return ['bytes' => $jpeg, 'mime' => 'image/jpeg'];
    }

    public static function isPdf(UploadedFile $file): bool
    {
        return strtolower($file->getClientOriginalExtension()) === 'pdf' || $file->getMimeType() === 'application/pdf';
    }

    /** Null when this server cannot open it, or has too little memory to (a 100-megapixel photo needs about 500 MB). */
    private static function open(string $raw): ?GdImage
    {
        $size = extension_loaded('gd') ? @getimagesizefromstring($raw) : false;
        if (! $size) {
            return null;
        }
        // 4 bytes for each dot: the photo itself, the smaller copy, and that copy again while it is turned.
        $dots = $size[0] * $size[1];
        $copy = $dots * min(1, self::MAX_SIDE / max($size[0], $size[1])) ** 2;
        $limit = self::memoryLimit();
        if ($limit > 0 && ($dots + 2 * $copy) * 4.2 > $limit - memory_get_usage()) {
            return null;
        }

        return @imagecreatefromstring($raw) ?: null;
    }

    private static function jpeg(GdImage $image, int $maxSide, int $turn, int $quality): string
    {
        $scale = min(1, $maxSide / max(imagesx($image), imagesy($image)));
        $width = max(1, (int) round(imagesx($image) * $scale));
        $height = max(1, (int) round(imagesy($image) * $scale));
        $page = imagecreatetruecolor($width, $height);
        imagefill($page, 0, 0, (int) imagecolorallocate($page, 255, 255, 255)); // A see-through PNG would turn black.
        imagecopyresampled($page, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        if ($turn % 360 !== 0) {
            $page = imagerotate($page, -$turn, 0) ?: $page;
        }
        ob_start();
        imagejpeg($page, null, $quality);

        return (string) ob_get_clean();
    }

    private static function memoryLimit(): int
    {
        $limit = trim((string) ini_get('memory_limit'));

        return (int) $limit * match (strtoupper(substr($limit, -1))) {
            'G' => 1024 ** 3, 'M' => 1024 ** 2, 'K' => 1024, default => 1,
        };
    }
}
