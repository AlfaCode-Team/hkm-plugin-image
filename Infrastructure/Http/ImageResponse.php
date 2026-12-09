<?php

declare(strict_types=1);

namespace Plugins\Image\Infrastructure\Http;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\Image\Domain\ValueObjects\TransformedImage;

/**
 * A derivative as an HTTP response: the right type, a validator, and a cache
 * lifetime — or a bare 304 when the browser already holds this exact derivative.
 */
final class ImageResponse
{
    public static function from(TransformedImage $image, ?string $ifNoneMatch, int $maxAge): Response
    {
        $headers = [
            'ETag'                   => $image->etag,
            // The URL carries its own signature and spec, so the same URL is
            // always the same picture: public caches may keep it.
            'Cache-Control'          => 'public, max-age=' . max(0, $maxAge),
            // A derivative is an image and nothing else; do not let a browser
            // second-guess that from the bytes. SecurityFilters' header stage
            // also sets it; kept so this does not depend on that policy, and
            // pinned by ImageResponseTest because no pipeline test can tell the two apart.
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($ifNoneMatch !== null && self::matches($ifNoneMatch, $image->etag)) {
            return (new Response('', 304))->withHeaders($headers);
        }

        return (new Response($image->contents, 200))->withHeaders($headers + [
            'Content-Type'        => $image->format->mimeType(),
            'Content-Length'      => (string) strlen($image->contents),
            'Content-Disposition' => 'inline',
        ]);
    }

    /** If-None-Match may list several validators, or be `*`; a weak prefix does not matter for GET. */
    private static function matches(string $header, string $etag): bool
    {
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || preg_replace('~^W/~', '', $candidate) === $etag) {
                return true;
            }
        }

        return false;
    }
}
