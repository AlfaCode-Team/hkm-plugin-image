<?php

declare(strict_types=1);

namespace Plugins\Image\Application\Services;

use Plugins\Image\API\Contracts\ImageProcessorContract;
use Plugins\Image\Application\Contracts\PixelGridReaderContract;
use Plugins\Image\Domain\Support\SaliencyFinder;
use Plugins\Image\Domain\ValueObjects\FocalAnalysis;
use Plugins\Image\Domain\ValueObjects\ImageFormat;
use Plugins\Image\Domain\ValueObjects\ResizeMode;

/**
 * Locates the subject of an image, in the frame a person sees it.
 *
 * ROTATION: WHY THIS HAS NO unrotate()
 * ------------------------------------
 * Appwrite's Autogravity returns a point from a remote detector and then
 * unrotate()s it by the EXIF orientation, because the detector looks at the
 * upright picture while the cropper cuts the STORED, sideways pixels. Two
 * frames, so a translation between them, and the translation is the part that is
 * invisible until a portrait is beheaded.
 *
 * This detector never has two frames. It asks the engine for a thumbnail, and
 * every engine applies the EXIF orientation while decoding (a promise pinned by
 * EngineConformanceTestCase), so the thumbnail is already upright. The crop that
 * follows is made by the same engines, which also work upright
 * (ImageProcessorContract::crop() says so). Measure upright, cut upright;
 * nothing to rotate back. FocalPointTest drives all eight EXIF orientations
 * through it, including the four mirrored ones Autogravity's unrotate() does not
 * handle.
 *
 * THE UPRIGHT SIZE
 * ----------------
 * dimensions() reads the file HEADER, which for a sideways photo is the stored
 * size, not the upright one. Rather than parse EXIF a second time (and risk
 * disagreeing with the engine about which formats carry orientation), the
 * upright size is inferred from what the engine actually returned: of the two
 * candidates — as stored, or swapped — the one whose aspect matches the
 * thumbnail wins. A square-ish image is ambiguous but then both candidates are
 * within a rounding step of each other, so either is right to the pixel the crop
 * needs.
 */
final class FocalPointDetector
{
    public function __construct(
        private readonly ImageProcessorContract $engine,
        private readonly PixelGridReaderContract $reader,
        private readonly int $sampleSize = 64,
    ) {}

    /** @throws \DomainException when $contents is not a decodable image */
    public function analyse(string $contents): FocalAnalysis
    {
        $raw   = $this->engine->dimensions($contents);
        $thumb = $this->engine->variants(
            $contents,
            ['sample' => [$this->sampleSize, $this->sampleSize]],
            ImageFormat::Png,
            null,
            ResizeMode::Contain,
        )['sample'];

        $swap = $this->mismatch($raw->height, $raw->width, $thumb->width, $thumb->height)
              < $this->mismatch($raw->width, $raw->height, $thumb->width, $thumb->height);

        return new FocalAnalysis(
            SaliencyFinder::find($this->reader->read($thumb->contents)),
            $swap ? $raw->height : $raw->width,
            $swap ? $raw->width : $raw->height,
        );
    }

    /** How far a candidate upright size is from what the engine produced, in thumbnail pixels. */
    private function mismatch(int $candidateW, int $candidateH, int $thumbW, int $thumbH): float
    {
        $scale = min($this->sampleSize / $candidateW, $this->sampleSize / $candidateH, 1.0);

        return abs($candidateW * $scale - $thumbW) + abs($candidateH * $scale - $thumbH);
    }
}
