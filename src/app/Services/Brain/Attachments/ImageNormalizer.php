<?php

namespace App\Services\Brain\Attachments;

use GdImage;
use RuntimeException;

/**
 * Writes a picture again as a plain JPEG. Writing it again drops everything that was in the
 * file besides the picture, like the place a photo was taken.
 */
class ImageNormalizer
{
    /** Whether this server can read and write pictures at all */
    public function available(): bool
    {
        return $this->hasGd();
    }

    protected function hasGd(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagejpeg') && (imagetypes() & IMG_JPG) !== 0;
    }

    /**
     * @return array{width: int, height: int} of the written file
     *
     * @throws AttachmentRejected when the picture cannot be decoded
     */
    public function toJpeg(string $source, string $target, int $longEdge): array
    {
        $orientation = $this->orientation($source);
        $picture = $this->decode($source);

        // Scaled before it is turned: a big photo would otherwise be held in memory twice
        $picture = $this->flatten($picture, $longEdge);
        $picture = $this->upright($picture, $orientation);

        if (! imagejpeg($picture, $target, (int) config('netsendo.brain_attachments.jpeg_quality'))) {
            throw new RuntimeException('The picture could not be written.');
        }

        return ['width' => imagesx($picture), 'height' => imagesy($picture)];
    }

    private function decode(string $source): GdImage
    {
        // A broken file raises warnings besides returning false
        $picture = @imagecreatefromstring((string) file_get_contents($source));

        if ($picture === false) {
            throw new AttachmentRejected('corrupt');
        }

        return $picture;
    }

    /** Onto white, because JPEG has no transparency, and never larger than it was */
    private function flatten(GdImage $picture, int $longEdge): GdImage
    {
        $width = imagesx($picture);
        $height = imagesy($picture);
        $scale = min(1, $longEdge / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $flat = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));

        // Without an alpha channel one colour can be marked transparent, and only this copy skips it
        $colourKey = imageistruecolor($picture) && imagecolortransparent($picture) >= 0;
        $copy = $colourKey ? 'imagecopyresized' : 'imagecopyresampled';
        $copy($flat, $picture, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        return $flat;
    }

    /** Phones store a photo as the sensor saw it and only note how to turn it */
    private function orientation(string $source): int
    {
        // Slightly damaged files and EXIF data raise warnings, and the picture is still good
        if (! function_exists('exif_read_data') || (@getimagesize($source)[2] ?? null) !== IMAGETYPE_JPEG) {
            return 1;
        }

        return (int) (@exif_read_data($source)['Orientation'] ?? 1);
    }

    private function upright(GdImage $picture, int $orientation): GdImage
    {
        // imagerotate() turns counter-clockwise
        $angle = match ($orientation) {
            3 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };

        if ($angle !== 0) {
            $picture = imagerotate($picture, $angle, 0);
        }

        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($picture, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($picture, IMG_FLIP_VERTICAL);
        }

        return $picture;
    }
}
