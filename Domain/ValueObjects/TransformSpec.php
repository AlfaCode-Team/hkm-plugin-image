<?php

declare(strict_types=1);

namespace Plugins\Image\Domain\ValueObjects;

/**
 * What a derivative of a stored image should look like.
 *
 * Immutable and fully RESOLVED: the format and quality are never "unset", so
 * two requests that mean the same picture produce the same canonical() string
 * and therefore the same cache entry. That matters more than it looks — every
 * distinct canonical string is one more file on the storage backend, so
 * `w=300` and `w=300&fit=cover` (a proportional resize either way) must not be
 * two of them.
 *
 *   one dimension  -> proportional resize; `fit` is meaningless and is
 *                     normalised to Contain
 *   two dimensions -> fit decides: Cover (fill the box, crop the overflow),
 *                     Contain (fit inside), Stretch (exact, may distort and
 *                     upscale), Smart (Cover, but crop around the focal point)
 *   neither        -> format / quality conversion at the original size
 *
 * Nothing here upscales except Stretch: a request for 4000 px of an 800 px
 * source is answered at 800, the same rule ResizeMode documents.
 */
final readonly class TransformSpec
{
    public ResizeMode $fit;

    public function __construct(
        public ?int $width,
        public ?int $height,
        ResizeMode $fit,
        public ImageFormat $format,
        public int $quality,
        public string $version = '',
    ) {
        if (($width !== null && $width < 1) || ($height !== null && $height < 1)) {
            throw new \DomainException('Image: a transform dimension must be at least 1 pixel.');
        }
        if ($format === ImageFormat::Gif) {
            throw new \DomainException('Image: derivatives are served as jpeg, png, webp or avif.');
        }
        if ($quality < 1 || $quality > 100) {
            throw new \DomainException('Image: transform quality must be between 1 and 100.');
        }
        if (preg_match('/^[A-Za-z0-9._-]{0,64}$/D', $version) !== 1) {
            throw new \DomainException('Image: a transform version tag is at most 64 characters of A-Z a-z 0-9 . _ -');
        }

        $this->fit = ($width === null || $height === null) ? ResizeMode::Contain : $fit;
    }

    public function isBox(): bool
    {
        return $this->width !== null && $this->height !== null;
    }

    /**
     * The stable text form: the cache key is derived from it, so a field added
     * here changes every key, which is correct — an old derivative cannot
     * satisfy a spec it never knew about.
     */
    public function canonical(): string
    {
        return sprintf(
            'w=%s&h=%s&fit=%s&fmt=%s&q=%d&v=%s',
            $this->width ?? '',
            $this->height ?? '',
            strtolower($this->fit->name),
            $this->format->value,
            $this->quality,
            $this->version,
        );
    }
}
