<?php

declare(strict_types=1);

namespace Plugins\Image\Application\Contracts;

use Plugins\Image\Domain\ValueObjects\PixelGrid;

/**
 * Reads the pixels of a SMALL encoded image. The seam exists so the focal-point
 * detector depends on "something that can read a thumbnail" and not on ext-gd;
 * the one implementation is Infrastructure\Analysis\GdPixelGridReader.
 */
interface PixelGridReaderContract
{
    /** @throws \DomainException when the bytes are not a decodable image */
    public function read(string $encoded): PixelGrid;
}
