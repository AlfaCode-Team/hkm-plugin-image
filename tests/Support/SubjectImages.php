<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Image\Support;

/**
 * Pictures with ONE obvious subject at a known place, stored the way a camera
 * stores them.
 *
 * The subject is placed in UPRIGHT coordinates (what a person sees) and the file
 * is then written in the raw, sideways layout an EXIF orientation implies, with
 * the tag spliced in. So a test can say "the subject is at 22% / 30% of the
 * picture" and have the file really contain it somewhere else, in the stored
 * frame — which is exactly the situation a focal-point implementation gets wrong
 * when it measures in one frame and crops in another.
 *
 * The mapping below is derived from the EXIF specification's wording for each
 * orientation (which stored edge is the visual top and which the visual left),
 * NOT copied from any engine, so it is an independent check of them. For a
 * normalised point it reads, stored (rx, ry) <- upright (ux, uy):
 *
 *   1 as is           (ux, uy)        5 transpose       (uy, ux)
 *   2 mirror          (1-ux, uy)      6 rotate 90 CW    (uy, 1-ux)
 *   3 rotate 180      (1-ux, 1-uy)    7 transverse      (1-uy, 1-ux)
 *   4 flip vertical   (ux, 1-uy)      8 rotate 270 CW   (1-uy, ux)
 *
 * (6 and 8 are Appwrite's Autogravity::unrotate(90) and unrotate(270).)
 */
final class SubjectImages
{
    /** Stored point for an upright point, per EXIF orientation. @return array{0: float, 1: float} */
    public static function storedPoint(int $orientation, float $ux, float $uy): array
    {
        return match ($orientation) {
            1       => [$ux, $uy],
            2       => [1 - $ux, $uy],
            3       => [1 - $ux, 1 - $uy],
            4       => [$ux, 1 - $uy],
            5       => [$uy, $ux],
            6       => [$uy, 1 - $ux],
            7       => [1 - $uy, 1 - $ux],
            8       => [1 - $uy, $ux],
            default => throw new \InvalidArgumentException("orientation {$orientation}"),
        };
    }

    /** A JPEG whose upright picture is $uprightW x $uprightH with the subject at ($ux, $uy), tagged $orientation. */
    public static function jpeg(float $ux, float $uy, int $orientation = 1, int $uprightW = 240, int $uprightH = 160, int $quality = 92): string
    {
        $jpeg = self::capture(static fn () => imagejpeg(self::canvas($ux, $uy, $orientation, $uprightW, $uprightH), null, $quality));

        return $orientation > 1 ? self::withOrientation($jpeg, $orientation) : $jpeg;
    }

    /** The same picture as a PNG (no EXIF: PNG has no orientation tag, so it is stored upright). */
    public static function png(float $ux, float $uy, int $uprightW = 240, int $uprightH = 160): string
    {
        return self::capture(static fn () => imagepng(self::canvas($ux, $uy, 1, $uprightW, $uprightH)));
    }

    private static function canvas(float $ux, float $uy, int $orientation, int $uprightW, int $uprightH): \GdImage
    {
        $swap = $orientation >= 5;
        $rawW = $swap ? $uprightH : $uprightW;
        $rawH = $swap ? $uprightW : $uprightH;

        $img = imagecreatetruecolor($rawW, $rawH);
        imagefill($img, 0, 0, imagecolorallocate($img, 236, 236, 228));

        [$rx, $ry] = self::storedPoint($orientation, $ux, $uy);
        $cx = (int) round($rx * $rawW);
        $cy = (int) round($ry * $rawH);
        $d  = (int) round(min($rawW, $rawH) * 0.30);

        imagefilledellipse($img, $cx, $cy, $d, $d, imagecolorallocate($img, 214, 24, 24));
        imagefilledellipse($img, $cx, $cy, (int) ($d * 0.45), (int) ($d * 0.45), imagecolorallocate($img, 250, 214, 20));

        return $img;
    }

    /** Fraction of pixels that are clearly the subject's red. */
    public static function redFraction(string $encoded): float
    {
        $img = imagecreatefromstring($encoded);
        $w   = imagesx($img);
        $h   = imagesy($img);
        $red = 0;

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($img, $x, $y);
                if ((($c >> 16) & 0xFF) > 170 && (($c >> 8) & 0xFF) < 90 && ($c & 0xFF) < 90) {
                    $red++;
                }
            }
        }

        return $red / ($w * $h);
    }

    /** Centroid of the red pixels as fractions of the picture, or null when there are none. @return array{0: float, 1: float}|null */
    public static function redCentroid(string $encoded): ?array
    {
        $img = imagecreatefromstring($encoded);
        $w   = imagesx($img);
        $h   = imagesy($img);
        $n   = 0;
        $sx  = $sy = 0.0;

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($img, $x, $y);
                if ((($c >> 16) & 0xFF) > 170 && (($c >> 8) & 0xFF) < 90 && ($c & 0xFF) < 90) {
                    $n++;
                    $sx += ($x + 0.5) / $w;
                    $sy += ($y + 0.5) / $h;
                }
            }
        }

        return $n === 0 ? null : [$sx / $n, $sy / $n];
    }

    private static function capture(callable $write): string
    {
        ob_start();
        $write();

        return (string) ob_get_clean();
    }

    /** Splices a minimal big-endian EXIF APP1 (one IFD0 Orientation entry) after the SOI marker. */
    private static function withOrientation(string $jpeg, int $orientation): string
    {
        $tiff    = "MM\x00\x2A" . pack('N', 8) . pack('n', 1)
                 . pack('n', 0x0112) . pack('n', 3) . pack('N', 1) . pack('n', $orientation) . "\x00\x00"
                 . pack('N', 0);
        $payload = "Exif\x00\x00" . $tiff;

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }
}
