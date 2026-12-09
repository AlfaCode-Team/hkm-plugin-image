<?php

declare(strict_types=1);

namespace Plugins\Image\Domain\ValueObjects;

/**
 * A small raster as plain integers — what saliency analysis reads. Analysis is
 * run on a thumbnail (a few thousand cells), never on the original, so a flat
 * list of packed values is both enough and cheap.
 *
 * Each cell is packed 0xAARRGGBB with AA = OPACITY (255 opaque), the opposite
 * sense to GD's alpha byte, so "weight by alpha" reads the obvious way.
 */
final readonly class PixelGrid
{
    /** @param list<int> $cells row-major, width * height entries */
    public function __construct(
        public int $width,
        public int $height,
        public array $cells,
    ) {
        if ($width < 1 || $height < 1 || count($cells) !== $width * $height) {
            throw new \DomainException('Image: a pixel grid needs width * height cells.');
        }
    }
}
