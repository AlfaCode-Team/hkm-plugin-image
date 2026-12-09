<?php

declare(strict_types=1);

namespace Plugins\Image\Domain\Support;

use Plugins\Image\Domain\ValueObjects\FocalPoint;
use Plugins\Image\Domain\ValueObjects\PixelGrid;

/**
 * Finds where the subject of a picture is, with no model and no dependency.
 *
 * WHAT "SALIENT" MEANS HERE
 * -------------------------
 * Two cheap signals, each normalised to 0..1 and averaged:
 *
 *   contrast  how far a cell's colour is from the picture's average colour.
 *             A flat-coloured subject on a plain background has NO edges
 *             inside it, so an edge detector alone would see only its
 *             outline; the contrast term lights up its whole body.
 *   edges     luminance gradient magnitude. Catches texture and fine detail
 *             (a face, text, foliage) that sits close to the average colour.
 *
 * Transparent cells count for nothing, so a cut-out logo is framed by its
 * artwork, not by its empty margin.
 *
 * FROM A MAP TO A POINT
 * ---------------------
 * The centroid of the whole map is the wrong answer: a busy background pulls it
 * to the middle of the frame, which is what a plain centre crop already does.
 * So: find the window (a third of each side) holding the most saliency, using a
 * summed-area table, then run a few rounds of mean-shift — move the window to
 * the saliency-weighted centroid inside it and repeat — so the answer settles
 * on the subject and not on whichever corner of it the first window caught.
 *
 * A picture with no signal at all (a flat fill) has no subject; it answers the
 * centre rather than inventing one.
 *
 * Pure and deterministic: the same grid always gives the same point, which is
 * what lets a derivative be cached by its URL.
 */
final class SaliencyFinder
{
    /** Window side as a fraction of the grid side. */
    private const WINDOW = 1 / 3;

    private const SHIFT_ROUNDS = 6;

    /** Below this, total saliency is treated as "nothing to look at". */
    private const NOISE_FLOOR = 1e-6;

    public static function find(PixelGrid $grid): FocalPoint
    {
        $w = $grid->width;
        $h = $grid->height;

        $saliency = self::saliency($grid);
        if ($saliency === null) {
            return FocalPoint::centre();
        }

        $winW = max(1, (int) round($w * self::WINDOW));
        $winH = max(1, (int) round($h * self::WINDOW));

        [$left, $top] = self::bestWindow($saliency, $w, $h, $winW, $winH);

        $cx = $left + $winW / 2;
        $cy = $top + $winH / 2;

        for ($round = 0; $round < self::SHIFT_ROUNDS; $round++) {
            $left = (int) max(0, min($w - $winW, round($cx - $winW / 2)));
            $top  = (int) max(0, min($h - $winH, round($cy - $winH / 2)));

            [$mx, $my, $mass] = self::centroid($saliency, $w, $left, $top, $winW, $winH);
            if ($mass < self::NOISE_FLOOR) {
                break;
            }
            $moved = abs($mx - $cx) + abs($my - $cy);
            $cx    = $mx;
            $cy    = $my;
            if ($moved < 0.25) {
                break;
            }
        }

        return new FocalPoint(
            max(0.0, min(1.0, $cx / $w)),
            max(0.0, min(1.0, $cy / $h)),
        );
    }

    /**
     * @return list<float>|null row-major saliency 0..1, or null when the
     *                          picture has nothing to look at
     */
    private static function saliency(PixelGrid $grid): ?array
    {
        $w = $grid->width;
        $h = $grid->height;
        $n = $w * $h;

        $r = $g = $b = $lum = $opacity = [];
        $sumR = $sumG = $sumB = $sumO = 0.0;

        foreach ($grid->cells as $i => $px) {
            $o = (($px >> 24) & 0xFF) / 255;
            $rr = ($px >> 16) & 0xFF;
            $gg = ($px >> 8) & 0xFF;
            $bb = $px & 0xFF;

            $r[$i] = $rr;
            $g[$i] = $gg;
            $b[$i] = $bb;
            $opacity[$i] = $o;
            $lum[$i] = 0.299 * $rr + 0.587 * $gg + 0.114 * $bb;

            $sumR += $rr * $o;
            $sumG += $gg * $o;
            $sumB += $bb * $o;
            $sumO += $o;
        }

        if ($sumO <= 0.0) {
            return null; // fully transparent
        }

        $meanR = $sumR / $sumO;
        $meanG = $sumG / $sumO;
        $meanB = $sumB / $sumO;

        $contrast = $edges = [];
        $maxContrast = $maxEdge = 0.0;

        for ($y = 0; $y < $h; $y++) {
            $up   = max(0, $y - 1) * $w;
            $down = min($h - 1, $y + 1) * $w;
            $row  = $y * $w;

            for ($x = 0; $x < $w; $x++) {
                $i = $row + $x;

                $dr = $r[$i] - $meanR;
                $dg = $g[$i] - $meanG;
                $db = $b[$i] - $meanB;
                $c  = sqrt($dr * $dr + $dg * $dg + $db * $db) * $opacity[$i];

                // Neighbours are CLAMPED at the border rather than treated as
                // zero: a zero would invent a bright edge along every side of
                // the picture, and the "subject" would always be the frame.
                $gx = $lum[$row + min($w - 1, $x + 1)] - $lum[$row + max(0, $x - 1)];
                $gy = $lum[$down + $x] - $lum[$up + $x];
                $e  = sqrt($gx * $gx + $gy * $gy) * $opacity[$i];

                $contrast[$i] = $c;
                $edges[$i]    = $e;
                $maxContrast  = max($maxContrast, $c);
                $maxEdge      = max($maxEdge, $e);
            }
        }

        if ($maxContrast < 1.0 && $maxEdge < 1.0) {
            return null; // a flat fill: under one level of difference anywhere
        }

        $saliency = [];
        $total    = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $s = 0.5 * ($maxContrast > 0 ? $contrast[$i] / $maxContrast : 0.0)
               + 0.5 * ($maxEdge > 0 ? $edges[$i] / $maxEdge : 0.0);
            // Squared: sharpens the map so a faintly busy background cannot
            // outvote a real subject by sheer area.
            $s *= $s;

            $saliency[$i] = $s;
            $total       += $s;
        }

        return $total < self::NOISE_FLOOR ? null : $saliency;
    }

    /**
     * Top-left of the window with the most saliency (summed-area table, so each
     * candidate is four lookups). Ties go to the window nearest the centre — a
     * deliberate prior: when nothing stands out, the middle is the safest crop.
     *
     * @param list<float> $saliency
     * @return array{0: int, 1: int}
     */
    private static function bestWindow(array $saliency, int $w, int $h, int $winW, int $winH): array
    {
        $stride = $w + 1;
        $sat    = array_fill(0, $stride * ($h + 1), 0.0);

        for ($y = 1; $y <= $h; $y++) {
            $rowSum = 0.0;
            for ($x = 1; $x <= $w; $x++) {
                $rowSum += $saliency[($y - 1) * $w + ($x - 1)];
                $sat[$y * $stride + $x] = $sat[($y - 1) * $stride + $x] + $rowSum;
            }
        }

        $best      = [0, 0];
        $bestSum   = -1.0;
        $bestDist  = INF;
        $midX      = ($w - $winW) / 2;
        $midY      = ($h - $winH) / 2;

        for ($top = 0; $top <= $h - $winH; $top++) {
            for ($left = 0; $left <= $w - $winW; $left++) {
                $sum = $sat[($top + $winH) * $stride + $left + $winW]
                     - $sat[$top * $stride + $left + $winW]
                     - $sat[($top + $winH) * $stride + $left]
                     + $sat[$top * $stride + $left];

                $dist = ($left - $midX) ** 2 + ($top - $midY) ** 2;

                // 1e-9 relative: float noise must not decide between windows
                // that are, for any practical purpose, equal.
                if ($sum > $bestSum * (1 + 1e-9) || (abs($sum - $bestSum) <= abs($bestSum) * 1e-9 && $dist < $bestDist)) {
                    $best     = [$left, $top];
                    $bestSum  = $sum;
                    $bestDist = $dist;
                }
            }
        }

        return $best;
    }

    /**
     * Saliency-weighted centroid of a window, in cell units (cell centres).
     *
     * @param list<float> $saliency
     * @return array{0: float, 1: float, 2: float} x, y, total mass
     */
    private static function centroid(array $saliency, int $w, int $left, int $top, int $winW, int $winH): array
    {
        $mass = $sx = $sy = 0.0;

        for ($y = $top; $y < $top + $winH; $y++) {
            for ($x = $left; $x < $left + $winW; $x++) {
                $s     = $saliency[$y * $w + $x];
                $mass += $s;
                $sx   += $s * ($x + 0.5);
                $sy   += $s * ($y + 0.5);
            }
        }

        return $mass > 0.0 ? [$sx / $mass, $sy / $mass, $mass] : [$left + $winW / 2, $top + $winH / 2, 0.0];
    }
}
