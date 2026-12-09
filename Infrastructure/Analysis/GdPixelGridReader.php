<?php

declare(strict_types=1);

namespace Plugins\Image\Infrastructure\Analysis;

use Plugins\Image\Application\Contracts\PixelGridReaderContract;
use Plugins\Image\Domain\ValueObjects\PixelGrid;

/**
 * Reads a thumbnail's pixels with ext-gd.
 *
 * GD is used even when IMAGE_DRIVER is vips or imagick because this only ever
 * sees the ~64x64 PNG an engine already produced: ext-gd is a hard requirement
 * of the plugin, it needs no FFI, and a few thousand imagecolorat() calls are
 * not worth a second code path per engine.
 *
 * GD's alpha is 0 (opaque) .. 127 (transparent); PixelGrid wants opacity
 * 0..255, so the sense is flipped here, once.
 */
final class GdPixelGridReader implements PixelGridReaderContract
{
    public function read(string $encoded): PixelGrid
    {
        $img = @imagecreatefromstring($encoded);
        if (!$img instanceof \GdImage) {
            throw new \DomainException('Image: could not read the analysis thumbnail.');
        }

        if (!imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }

        $w = imagesx($img);
        $h = imagesy($img);

        $cells = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgba    = imagecolorat($img, $x, $y);
                $opacity = (int) round((127 - (($rgba >> 24) & 0x7F)) * 255 / 127);
                $cells[] = ($opacity << 24) | ($rgba & 0xFFFFFF);
            }
        }

        return new PixelGrid($w, $h, $cells);
    }
}
