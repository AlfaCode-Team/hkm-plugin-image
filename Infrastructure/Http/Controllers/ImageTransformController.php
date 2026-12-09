<?php

declare(strict_types=1);

namespace Plugins\Image\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Image\API\Contracts\ImageTransformContract;
use Plugins\Image\Application\DTO\TransformRequestDTO;
use Plugins\Image\Infrastructure\Http\ImageResponse;

/**
 * GET /img/{path} — a derivative of a stored image.
 *
 * Reached only through the `signed` route filter (module.json), which has
 * already refused an unsigned, tampered or expired URL by the time this runs.
 */
final class ImageTransformController
{
    public function __construct(private readonly ImageTransformContract $images) {}

    public function show(Request $request, string $path): Response
    {
        $image = $this->images->transform($path, TransformRequestDTO::fromRequest($request)->spec);

        return ImageResponse::from($image, $request->header('If-None-Match'), (int) image_config('transform_cache_ttl', 604800));
    }
}
