<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Image;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugins\Image\API\Contracts\ImageProcessorContract;
use Plugins\Image\Application\Services\FocalPointDetector;
use Plugins\Image\Infrastructure\Analysis\GdPixelGridReader;
use Plugins\Image\Infrastructure\Engines\GdImageEngine;
use Plugins\Image\Infrastructure\Engines\VipsImageEngine;
use Plugins\Image\Provider;
use Tests\Unit\Plugins\Image\Support\SubjectImages;

/**
 * The point of "smart" crop is that the focal point is where the SUBJECT is in
 * the picture a person sees, whichever way the camera was held.
 *
 * Each case stores a picture with a subject at a known upright position in all
 * eight EXIF orientations and asserts the detector reports that upright
 * position and the upright size. A detector that measured the stored pixels and
 * forgot to rotate the answer would pass orientation 1 and fail the other seven;
 * one that rotated when it should not would do the reverse. The subject sits at
 * (0.22, 0.30) on purpose — away from the centre and from every axis of
 * symmetry, so no flip or transposition can land on the same number.
 */
#[CoversClass(FocalPointDetector::class)]
final class FocalPointDetectorTest extends TestCase
{
    private const TOLERANCE = 0.09;

    /** @return iterable<string, array{string, int, int, int}> */
    public static function orientations(): iterable
    {
        foreach (['gd', 'vips'] as $engine) {
            foreach ([[240, 160], [160, 240]] as [$w, $h]) {
                foreach ([1, 2, 3, 4, 5, 6, 7, 8] as $o) {
                    yield "{$engine} {$w}x{$h} orientation {$o}" => [$engine, $o, $w, $h];
                }
            }
        }
    }

    private function engine(string $name): ImageProcessorContract
    {
        if ($name === 'vips') {
            $reason = Provider::vipsUnavailableReason();
            if ($reason !== null) {
                self::markTestSkipped("vips: {$reason}");
            }

            return new VipsImageEngine(90);
        }

        return new GdImageEngine(90);
    }

    #[DataProvider('orientations')]
    public function test_the_focal_point_tracks_the_subject_in_every_orientation(string $engine, int $orientation, int $w, int $h): void
    {
        $detector = new FocalPointDetector($this->engine($engine), new GdPixelGridReader());

        $analysis = $detector->analyse(SubjectImages::jpeg(0.22, 0.30, $orientation, $w, $h));

        self::assertEqualsWithDelta(0.22, $analysis->focal->x, self::TOLERANCE, "x, orientation {$orientation}");
        self::assertEqualsWithDelta(0.30, $analysis->focal->y, self::TOLERANCE, "y, orientation {$orientation}");
        self::assertSame([$w, $h], [$analysis->width, $analysis->height], 'the UPRIGHT size, not the stored one');
    }

    public function test_a_png_needs_no_orientation_and_is_measured_as_is(): void
    {
        $detector = new FocalPointDetector(new GdImageEngine(90), new GdPixelGridReader());

        $analysis = $detector->analyse(SubjectImages::png(0.75, 0.62));

        self::assertEqualsWithDelta(0.75, $analysis->focal->x, self::TOLERANCE);
        self::assertEqualsWithDelta(0.62, $analysis->focal->y, self::TOLERANCE);
    }

    public function test_the_subject_wins_over_the_centre_in_every_quadrant(): void
    {
        $detector = new FocalPointDetector(new GdImageEngine(90), new GdPixelGridReader());

        foreach ([[0.2, 0.2], [0.8, 0.2], [0.2, 0.8], [0.8, 0.8]] as [$x, $y]) {
            $focal = $detector->analyse(SubjectImages::png($x, $y))->focal;

            self::assertEqualsWithDelta($x, $focal->x, self::TOLERANCE, "x for subject at {$x},{$y}");
            self::assertEqualsWithDelta($y, $focal->y, self::TOLERANCE, "y for subject at {$x},{$y}");
        }
    }

    public function test_a_picture_with_no_subject_answers_the_centre(): void
    {
        $img = imagecreatetruecolor(120, 80);
        imagefill($img, 0, 0, imagecolorallocate($img, 90, 120, 200));
        ob_start();
        imagepng($img);
        $flat = (string) ob_get_clean();

        $focal = (new FocalPointDetector(new GdImageEngine(90), new GdPixelGridReader()))->analyse($flat)->focal;

        self::assertSame([0.5, 0.5], [$focal->x, $focal->y]);
    }

    public function test_an_undecodable_file_is_a_domain_error_not_a_crash(): void
    {
        $this->expectException(\DomainException::class);

        (new FocalPointDetector(new GdImageEngine(90), new GdPixelGridReader()))->analyse('this is not an image');
    }
}
