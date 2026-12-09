<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Image;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugins\Image\API\Contracts\ImageProcessorContract;
use Plugins\Image\Application\Services\DerivativeRenderer;
use Plugins\Image\Application\Services\FocalPointDetector;
use Plugins\Image\Domain\ValueObjects\ImageFormat;
use Plugins\Image\Domain\ValueObjects\ResizeMode;
use Plugins\Image\Domain\ValueObjects\TransformSpec;
use Plugins\Image\Infrastructure\Analysis\GdPixelGridReader;
use Plugins\Image\Infrastructure\Engines\GdImageEngine;
use Plugins\Image\Infrastructure\Engines\VipsImageEngine;
use Plugins\Image\Provider;
use Tests\Unit\Plugins\Image\Support\SubjectImages;

/**
 * Derivatives, actually rendered: the bytes are decoded again and their size,
 * format and content are measured, on both engines that are installable here.
 */
#[CoversClass(DerivativeRenderer::class)]
#[CoversClass(TransformSpec::class)]
final class DerivativeRendererTest extends TestCase
{
    private function renderer(string $engine): DerivativeRenderer
    {
        if ($engine === 'vips') {
            $reason = Provider::vipsUnavailableReason();
            if ($reason !== null) {
                self::markTestSkipped("vips: {$reason}");
            }
            $e = new VipsImageEngine(90);
        } else {
            $e = new GdImageEngine(90);
        }

        return $this->rendererFor($e);
    }

    private function rendererFor(ImageProcessorContract $engine): DerivativeRenderer
    {
        return new DerivativeRenderer($engine, new FocalPointDetector($engine, new GdPixelGridReader()), 4096);
    }

    private static function spec(?int $w, ?int $h, ResizeMode $fit = ResizeMode::Cover, ImageFormat $format = ImageFormat::Webp, int $q = 80): TransformSpec
    {
        return new TransformSpec($w, $h, $fit, $format, $q);
    }

    /** @return array{int, int, string} */
    private static function measure(string $bytes): array
    {
        $info = getimagesizefromstring($bytes);
        self::assertIsArray($info, 'the output must decode as an image');

        return [$info[0], $info[1], $info['mime']];
    }

    /** @return iterable<string, array{string, ImageFormat}> */
    public static function enginesAndFormats(): iterable
    {
        foreach (['gd', 'vips'] as $engine) {
            foreach ([ImageFormat::Jpeg, ImageFormat::Png, ImageFormat::Webp, ImageFormat::Avif] as $format) {
                yield "{$engine} {$format->value}" => [$engine, $format];
            }
        }
    }

    #[DataProvider('enginesAndFormats')]
    public function test_every_output_format_is_really_that_format_at_the_requested_size(string $engine, ImageFormat $format): void
    {
        $out = $this->renderer($engine)->render(SubjectImages::jpeg(0.3, 0.4), self::spec(120, 80, ResizeMode::Cover, $format));

        self::assertSame([120, 80, $format->mimeType()], self::measure($out));
    }

    /** @return iterable<string, array{string}> */
    public static function engines(): iterable
    {
        yield 'gd' => ['gd'];
        yield 'vips' => ['vips'];
    }

    #[DataProvider('engines')]
    public function test_fit_modes_produce_the_documented_geometry(string $engine): void
    {
        $r   = $this->renderer($engine);
        $src = SubjectImages::jpeg(0.3, 0.4); // 240x160

        self::assertSame([100, 100], array_slice(self::measure($r->render($src, self::spec(100, 100, ResizeMode::Cover))), 0, 2), 'cover fills the box exactly');
        self::assertSame([100, 67], array_slice(self::measure($r->render($src, self::spec(100, 100, ResizeMode::Contain))), 0, 2), 'contain fits inside it');
        self::assertSame([100, 30], array_slice(self::measure($r->render($src, self::spec(100, 30, ResizeMode::Stretch))), 0, 2), 'stretch is exact');
        self::assertSame([100, 100], array_slice(self::measure($r->render($src, self::spec(100, 100, ResizeMode::Smart))), 0, 2), 'smart fills the box exactly');
    }

    #[DataProvider('engines')]
    public function test_one_dimension_is_a_proportional_resize_whatever_fit_says(string $engine): void
    {
        $r   = $this->renderer($engine);
        $src = SubjectImages::jpeg(0.3, 0.4); // 240x160

        self::assertSame([120, 80], array_slice(self::measure($r->render($src, self::spec(120, null, ResizeMode::Cover))), 0, 2));
        self::assertSame([90, 60], array_slice(self::measure($r->render($src, self::spec(null, 60, ResizeMode::Stretch))), 0, 2), 'height alone decides, width follows');
    }

    #[DataProvider('engines')]
    public function test_no_dimensions_only_converts(string $engine): void
    {
        $out = $this->renderer($engine)->render(SubjectImages::png(0.3, 0.4), self::spec(null, null, ResizeMode::Cover, ImageFormat::Jpeg));

        self::assertSame([240, 160, 'image/jpeg'], self::measure($out));
    }

    #[DataProvider('engines')]
    public function test_a_small_source_is_not_upscaled(string $engine): void
    {
        $r   = $this->renderer($engine);
        $src = SubjectImages::png(0.3, 0.4, 80, 60);

        self::assertSame([80, 60], array_slice(self::measure($r->render($src, self::spec(400, null))), 0, 2), 'width');
        self::assertSame([80, 60], array_slice(self::measure($r->render($src, self::spec(null, 300))), 0, 2), 'height');
        // A 200x200 box over an 80x60 source: the largest 1:1 window that fits.
        self::assertSame([60, 60], array_slice(self::measure($r->render($src, self::spec(200, 200, ResizeMode::Smart))), 0, 2), 'smart');
        // Plain Cover over a too-small source is NOT asserted: GD cuts the 60x60
        // window, libvips hands back the whole 80x60 (measured). That divergence
        // is in the engines, predates this endpoint, and is why Smart — which
        // does its own geometry — is the same on both.
    }

    #[DataProvider('engines')]
    public function test_stretch_is_the_one_mode_that_upscales(string $engine): void
    {
        $out = $this->renderer($engine)->render(SubjectImages::png(0.3, 0.4, 80, 60), self::spec(200, 200, ResizeMode::Stretch));

        self::assertSame([200, 200], array_slice(self::measure($out), 0, 2));
    }

    // ── smart crop ───────────────────────────────────────────────────────────

    /** @return iterable<string, array{string, int, int, int}> */
    public static function smartCases(): iterable
    {
        foreach (['gd', 'vips'] as $engine) {
            foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $o) {
                // Landscape: a 60 px-wide strip of a 240x160 picture, subject at the LEFT.
                yield "{$engine} landscape o={$o}" => [$engine, $o, 240, 160];
                // Portrait: a wide, short strip of a 160x240 picture, subject near the TOP — the "beheaded thumbnail".
                yield "{$engine} portrait o={$o}" => [$engine, $o, 160, 240];
            }
        }
    }

    #[DataProvider('smartCases')]
    public function test_smart_crop_keeps_the_subject_in_frame_in_every_orientation(string $engine, int $orientation, int $uw, int $uh): void
    {
        $r = $this->renderer($engine);

        // Subject at the left edge of a landscape, near the top of a portrait.
        [$ux, $uy] = $uw > $uh ? [0.18, 0.5] : [0.5, 0.15];
        // A box whose shape is the opposite of the picture's, so the crop must
        // discard most of the frame and where the window goes decides everything.
        [$w, $h] = $uw > $uh ? [40, 160] : [160, 40];

        $src   = SubjectImages::jpeg($ux, $uy, $orientation, $uw, $uh);
        $smart = $r->render($src, self::spec($w, $h, ResizeMode::Smart, ImageFormat::Png));
        $plain = $r->render($src, self::spec($w, $h, ResizeMode::Cover, ImageFormat::Png));

        self::assertSame([$w, $h], array_slice(self::measure($smart), 0, 2));
        self::assertGreaterThan(0.08, SubjectImages::redFraction($smart), 'the subject is inside the smart crop');
        // The control: a centre crop of the same picture misses it, so the
        // assertion above is not satisfied by luck of the framing.
        self::assertLessThan(0.01, SubjectImages::redFraction($plain), 'a centre crop would have cut the subject out');
    }

    #[DataProvider('engines')]
    public function test_smart_crop_lands_the_subject_where_the_window_puts_it(string $engine): void
    {
        $r = $this->renderer($engine);

        // 240x160 picture, subject at x=0.5 of the picture's LEFT third.
        $out = $r->render(SubjectImages::jpeg(0.25, 0.5), self::spec(80, 160, ResizeMode::Smart, ImageFormat::Png));

        $c = SubjectImages::redCentroid($out);
        self::assertNotNull($c);
        // Window is 107 px of 160-high source at scale 1 -> 80 wide window; focal x = 60 px -> window starts at 20, subject at 40/80 = 0.5.
        self::assertEqualsWithDelta(0.5, $c[0], 0.12);
        self::assertEqualsWithDelta(0.5, $c[1], 0.12);
    }

    // ── metadata ─────────────────────────────────────────────────────────────

    #[DataProvider('engines')]
    public function test_no_exif_survives_into_a_derivative(string $engine): void
    {
        $r   = $this->renderer($engine);
        $src = SubjectImages::jpeg(0.3, 0.4, 6); // carries an EXIF APP1 segment

        self::assertStringContainsString('Exif', $src, 'the fixture really has EXIF');
        foreach ([ImageFormat::Jpeg, ImageFormat::Webp] as $format) {
            $out = $r->render($src, self::spec(100, null, ResizeMode::Contain, $format));
            self::assertStringNotContainsString('Exif', $out, "EXIF leaked into {$format->value}");
        }
    }

    #[DataProvider('engines')]
    public function test_a_sideways_photo_is_rendered_upright(string $engine): void
    {
        // Stored 160x240, tagged 6 -> upright 240x160.
        $out = $this->renderer($engine)->render(SubjectImages::jpeg(0.3, 0.4, 6), self::spec(120, null, ResizeMode::Contain, ImageFormat::Png));

        self::assertSame([120, 80], array_slice(self::measure($out), 0, 2));
    }

    // ── the value object ─────────────────────────────────────────────────────

    public function test_one_dimension_normalises_fit_so_equal_requests_share_a_cache_key(): void
    {
        self::assertSame(
            self::spec(300, null, ResizeMode::Cover)->canonical(),
            self::spec(300, null, ResizeMode::Smart)->canonical(),
        );
        self::assertNotSame(
            self::spec(300, 200, ResizeMode::Cover)->canonical(),
            self::spec(300, 200, ResizeMode::Smart)->canonical(),
        );
    }

    /** @return iterable<string, array{callable(): TransformSpec}> */
    public static function invalidSpecs(): iterable
    {
        yield 'zero width'  => [static fn () => new TransformSpec(0, 10, ResizeMode::Cover, ImageFormat::Webp, 80)];
        yield 'gif output'  => [static fn () => new TransformSpec(10, 10, ResizeMode::Cover, ImageFormat::Gif, 80)];
        yield 'quality 0'   => [static fn () => new TransformSpec(10, 10, ResizeMode::Cover, ImageFormat::Webp, 0)];
        yield 'quality 101' => [static fn () => new TransformSpec(10, 10, ResizeMode::Cover, ImageFormat::Webp, 101)];
        yield 'bad version' => [static fn () => new TransformSpec(10, 10, ResizeMode::Cover, ImageFormat::Webp, 80, "a/b")];
    }

    #[DataProvider('invalidSpecs')]
    public function test_an_invalid_spec_cannot_be_constructed(callable $make): void
    {
        $this->expectException(\DomainException::class);

        $make();
    }
}
