<?php

declare(strict_types=1);

namespace Plugins\Image\Application\Services;

use Plugins\Image\API\Contracts\ImageProcessorContract;
use Plugins\Image\Domain\ValueObjects\ImageFormat;
use Plugins\Image\Domain\ValueObjects\ResizeMode;
use Plugins\Image\Domain\ValueObjects\TransformSpec;

/**
 * Bytes in, derivative bytes out: a TransformSpec applied through whichever
 * engine is configured. No storage, no HTTP, so it is testable on its own and
 * is also what a queued job would call.
 *
 * Every output is a fresh encode, so EXIF/IPTC/XMP (GPS, camera serial) never
 * survives into a derivative — the same promise stripMetadata() makes, kept as a
 * side effect rather than as a step that could be forgotten.
 */
final class DerivativeRenderer
{
    public function __construct(
        private readonly ImageProcessorContract $engine,
        private readonly FocalPointDetector $detector,
        private readonly int $maxDimension = 4096,
    ) {}

    /**
     * @throws \DomainException if $contents is not a decodable image
     * @throws \AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\GatewayException on an engine failure
     */
    public function render(string $contents, TransformSpec $spec): string
    {
        if ($spec->width === null && $spec->height === null) {
            return $this->engine->convert($contents, $spec->format, $spec->quality);
        }

        if ($spec->fit === ResizeMode::Smart) {
            return $this->smart($contents, $spec);
        }

        // One dimension: a proportional resize. A height alone cannot be a
        // variant WIDTH, so it becomes a box as wide as anything may be and
        // Contain lets the height decide.
        $size = $spec->isBox()
            ? [$spec->width, $spec->height]
            : ($spec->width ?? [$this->maxDimension, $spec->height]);

        return $this->engine->variants($contents, ['d' => $size], $spec->format, $spec->quality, $spec->fit)['d']->contents;
    }

    /**
     * Cover, but the crop window is centred on the subject instead of the
     * middle.
     *
     * The picture is first scaled so the box is exactly covered, into a
     * LOSSLESS png; the window is then cut from that and only the window is
     * encoded in the final format. Cutting from the original instead would be
     * one more lossy generation for a jpeg/webp source (crop() re-encodes in the
     * source format) and would hold a full-size intermediate in memory.
     * Scaling first also makes the intermediate about the size of the answer.
     *
     * Never upscales, like Cover: a source smaller than the box is cut to the
     * largest window of the box's shape that fits.
     */
    private function smart(string $contents, TransformSpec $spec): string
    {
        $analysis = $this->detector->analyse($contents);

        $w = (int) $spec->width;
        $h = (int) $spec->height;
        $W = $analysis->width;
        $H = $analysis->height;

        $scale = min(1.0, max($w / $W, $h / $H));
        $sw    = max(1, (int) ceil($W * $scale));
        $sh    = max(1, (int) ceil($H * $scale));

        // The window: the box itself, or — when the source is too small to
        // cover it — the largest window with the box's aspect that fits.
        $k  = min(1.0, $sw / $w, $sh / $h);
        $ow = max(1, min($sw, (int) round($w * $k)));
        $oh = max(1, min($sh, (int) round($h * $k)));

        $scaled = $scale < 1.0
            ? $this->engine->variants($contents, ['s' => [$sw, $sh]], ImageFormat::Png, null, ResizeMode::Stretch)['s']->contents
            : $this->engine->convert($contents, ImageFormat::Png);

        $x = (int) max(0, min($sw - $ow, round($analysis->focal->x * $sw - $ow / 2)));
        $y = (int) max(0, min($sh - $oh, round($analysis->focal->y * $sh - $oh / 2)));

        return $this->engine->convert($this->engine->crop($scaled, $x, $y, $ow, $oh), $spec->format, $spec->quality);
    }
}
