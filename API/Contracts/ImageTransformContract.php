<?php

declare(strict_types=1);

namespace Plugins\Image\API\Contracts;

use Plugins\Image\Domain\ValueObjects\FocalPoint;
use Plugins\Image\Domain\ValueObjects\TransformedImage;
use Plugins\Image\Domain\ValueObjects\TransformSpec;

/**
 * Published contract for serving derivatives of STORED images (the signed
 * `/img/{path}` endpoint is its HTTP face). Where ImageProcessorContract is
 * bytes-to-bytes and persists nothing, this reads a source from StoragePort and
 * keeps what it renders there, so a derivative is computed once per
 * (path, spec).
 *
 * A route or job resolving it MUST declare `"requires": ["image.processing"]`.
 */
interface ImageTransformContract
{
    /**
     * The derivative of the stored image at $sourcePath, from cache when it
     * exists there.
     *
     * @throws \Plugins\Image\Application\Exceptions\SourceNotFoundException   nothing stored at $sourcePath (404)
     * @throws \Plugins\Image\Application\Exceptions\UnprocessableSourceException not a decodable image (422)
     * @throws \AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException on an engine failure
     */
    public function transform(string $sourcePath, TransformSpec $spec): TransformedImage;

    /**
     * Where the derivative lives on StoragePort (and the basis of its ETag).
     * Deterministic and cheap: it reads nothing, so a caller can ask whether a
     * derivative exists, or delete one, without rendering.
     */
    public function cacheKey(string $sourcePath, TransformSpec $spec): string;

    /**
     * Where the subject of $contents is, as fractions of the UPRIGHT picture.
     * The centre when the picture has no subject to find.
     *
     * @throws \DomainException if $contents is not a decodable image
     */
    public function focalPoint(string $contents): FocalPoint;
}
