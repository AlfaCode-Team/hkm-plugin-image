<?php

declare(strict_types=1);

namespace Plugins\Image\Domain\ValueObjects;

/** A finished derivative, plus whether it came out of the cache. */
final readonly class TransformedImage
{
    public function __construct(
        public string $contents,
        public ImageFormat $format,
        public string $etag,
        public bool $cached,
    ) {}
}
