<?php

declare(strict_types=1);

namespace Plugins\Image\Domain\ValueObjects;

/**
 * The point of an image a crop should keep in frame, as fractions of the
 * UPRIGHT picture: (0,0) is the top-left corner a person sees, (1,1) the
 * bottom-right.
 *
 * "Upright" is the whole contract, and it is where this kind of feature goes
 * wrong. A phone photo is stored sideways and tagged with an EXIF orientation;
 * a point measured on the stored pixels and applied to the upright picture (or
 * the reverse) lands a quarter-turn away from the subject, which crops a
 * portrait's head off. Appwrite's Autogravity handles it with an unrotate() on
 * its remote detector's answer, because that detector and its cropper work in
 * different frames. Here both work in the frame the ENGINE hands back after it
 * has applied the orientation, so nothing is ever translated between frames and
 * there is no unrotate(): see FocalPointDetector.
 */
final readonly class FocalPoint
{
    public function __construct(
        public float $x,
        public float $y,
    ) {
        if (!is_finite($x) || !is_finite($y) || $x < 0.0 || $x > 1.0 || $y < 0.0 || $y > 1.0) {
            throw new \DomainException('Image: a focal point must lie within the picture (0..1 on both axes).');
        }
    }

    public static function centre(): self
    {
        return new self(0.5, 0.5);
    }

    /** @return array{x: float, y: float} */
    public function toArray(): array
    {
        return ['x' => $this->x, 'y' => $this->y];
    }
}
