<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Image;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugins\Image\Domain\Support\SaliencyFinder;
use Plugins\Image\Domain\ValueObjects\FocalPoint;
use Plugins\Image\Domain\ValueObjects\PixelGrid;

#[CoversClass(SaliencyFinder::class)]
#[CoversClass(FocalPoint::class)]
#[CoversClass(PixelGrid::class)]
final class SaliencyFinderTest extends TestCase
{
    /** A $w x $h grid of $background with a $size-square of $subject whose top-left is ($sx, $sy). */
    private static function grid(int $w, int $h, int $background, int $sx = -1, int $sy = -1, int $size = 0, int $subject = 0xFFD61818): PixelGrid
    {
        $cells = array_fill(0, $w * $h, $background);
        for ($y = $sy; $y < $sy + $size; $y++) {
            for ($x = $sx; $x < $sx + $size; $x++) {
                if ($x >= 0 && $y >= 0 && $x < $w && $y < $h) {
                    $cells[$y * $w + $x] = $subject;
                }
            }
        }

        return new PixelGrid($w, $h, $cells);
    }

    /** @return iterable<string, array{int, int}> */
    public static function positions(): iterable
    {
        yield 'top-left'     => [4, 4];
        yield 'top-right'    => [52, 6];
        yield 'bottom-left'  => [6, 50];
        yield 'bottom-right' => [50, 48];
        yield 'off-centre'   => [14, 34];
    }

    #[DataProvider('positions')]
    public function test_the_point_lands_on_the_subject_not_the_frame(int $sx, int $sy): void
    {
        $grid  = self::grid(64, 64, 0xFFECECE4, $sx, $sy, 10);
        $focal = SaliencyFinder::find($grid);

        self::assertEqualsWithDelta(($sx + 5) / 64, $focal->x, 0.06);
        self::assertEqualsWithDelta(($sy + 5) / 64, $focal->y, 0.06);
    }

    public function test_a_wide_picture_is_measured_per_axis(): void
    {
        $focal = SaliencyFinder::find(self::grid(64, 36, 0xFFECECE4, 8, 20, 8));

        self::assertEqualsWithDelta(12 / 64, $focal->x, 0.07);
        self::assertEqualsWithDelta(24 / 36, $focal->y, 0.09);
    }

    public function test_a_flat_picture_has_no_subject_and_answers_the_centre(): void
    {
        $focal = SaliencyFinder::find(self::grid(32, 32, 0xFF3366CC));

        self::assertSame([0.5, 0.5], [$focal->x, $focal->y]);
    }

    public function test_encoder_noise_below_one_level_is_not_mistaken_for_a_subject(): void
    {
        // One cell a single level of blue away from a flat fill: what a lossy
        // encoder leaves on a plain background. Normalising that to full scale
        // would crown the noisy cell the "subject".
        $cells     = array_fill(0, 64 * 64, 0xFF808080);
        $cells[5 * 64 + 5] = 0xFF808081;

        $focal = SaliencyFinder::find(new PixelGrid(64, 64, $cells));

        self::assertSame([0.5, 0.5], [$focal->x, $focal->y]);
    }

    public function test_a_fully_transparent_picture_answers_the_centre(): void
    {
        $focal = SaliencyFinder::find(self::grid(16, 16, 0x00FF0000, 2, 2, 5, 0x00FF0000));

        self::assertSame([0.5, 0.5], [$focal->x, $focal->y]);
    }

    public function test_transparent_margins_do_not_pull_the_point_away_from_the_artwork(): void
    {
        // Opaque 8x8 artwork in the top-left of an otherwise clear 64x64 canvas.
        $focal = SaliencyFinder::find(self::grid(64, 64, 0x00000000, 4, 4, 8, 0xFF2040E0));

        self::assertLessThan(0.25, $focal->x);
        self::assertLessThan(0.25, $focal->y);
    }

    public function test_it_is_deterministic(): void
    {
        $grid = self::grid(64, 64, 0xFFECECE4, 30, 12, 9);

        self::assertEquals(SaliencyFinder::find($grid), SaliencyFinder::find($grid));
    }

    public function test_a_one_cell_picture_does_not_crash(): void
    {
        $focal = SaliencyFinder::find(new PixelGrid(1, 1, [0xFF123456]));

        self::assertSame([0.5, 0.5], [$focal->x, $focal->y]);
    }

    public function test_a_grid_must_have_width_times_height_cells(): void
    {
        $this->expectException(\DomainException::class);

        new PixelGrid(4, 4, [0xFF000000]);
    }

    public function test_a_focal_point_must_lie_inside_the_picture(): void
    {
        $this->expectException(\DomainException::class);

        new FocalPoint(1.2, 0.5);
    }

    public function test_a_focal_point_rejects_nan(): void
    {
        $this->expectException(\DomainException::class);

        new FocalPoint(NAN, 0.5);
    }
}
