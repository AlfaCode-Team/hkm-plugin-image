<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Image;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\Image\Domain\ValueObjects\ImageFormat;
use Plugins\Image\Domain\ValueObjects\TransformedImage;
use Plugins\Image\Infrastructure\Http\ImageResponse;

#[CoversClass(ImageResponse::class)]
final class ImageResponseTest extends TestCase
{
    private static function image(): TransformedImage
    {
        return new TransformedImage('BYTES', ImageFormat::Avif, '"abc123"', false);
    }

    public function test_a_full_response_carries_type_length_validator_and_cache_lifetime(): void
    {
        $r = ImageResponse::from(self::image(), null, 3600);

        self::assertSame(200, $r->status());
        self::assertSame('BYTES', $r->body());
        self::assertSame('image/avif', $r->headers()['Content-Type'] ?? $r->headers()['content-type'] ?? null);
        self::assertSame('5', $r->headers()['Content-Length'] ?? $r->headers()['content-length'] ?? null);
        self::assertSame('"abc123"', $r->headers()['ETag'] ?? $r->headers()['etag'] ?? null);
        self::assertStringContainsString('max-age=3600', $r->headers()['Cache-Control'] ?? $r->headers()['cache-control'] ?? '');
    }

    /**
     * SecurityFilters' SecurityHeadersStage also sets this on every response, so
     * a full-pipeline test cannot tell whether THIS class did. It is kept (and
     * pinned here) because a derivative is an image and nothing else, and that
     * must not depend on how another plugin's header policy is configured.
     */
    public function test_a_derivative_forbids_content_sniffing_on_its_own(): void
    {
        $headers = array_change_key_case(ImageResponse::from(self::image(), null, 0)->headers(), CASE_LOWER);

        self::assertSame('nosniff', $headers['x-content-type-options'] ?? null);
    }

    public function test_a_matching_validator_is_a_bodiless_304_that_still_carries_the_validator(): void
    {
        foreach (['"abc123"', 'W/"abc123"', '"zzz", "abc123"', '*'] as $header) {
            $r = ImageResponse::from(self::image(), $header, 60);

            self::assertSame(304, $r->status(), $header);
            self::assertSame('', $r->body(), $header);
            self::assertSame('"abc123"', array_change_key_case($r->headers(), CASE_LOWER)['etag'] ?? null, $header);
        }
    }

    public function test_a_different_validator_gets_the_image(): void
    {
        self::assertSame(200, ImageResponse::from(self::image(), '"other"', 60)->status());
    }
}
