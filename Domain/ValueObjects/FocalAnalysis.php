<?php

declare(strict_types=1);

namespace Plugins\Image\Domain\ValueObjects;

/** A focal point together with the UPRIGHT size of the picture it was measured on. */
final readonly class FocalAnalysis
{
    public function __construct(
        public FocalPoint $focal,
        public int $width,
        public int $height,
    ) {}
}
