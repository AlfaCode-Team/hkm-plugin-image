<?php

declare(strict_types=1);

namespace Plugins\Image\Application\DTO;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use Plugins\Image\Domain\ValueObjects\ImageFormat;
use Plugins\Image\Domain\ValueObjects\ResizeMode;
use Plugins\Image\Domain\ValueObjects\TransformSpec;

/**
 * The query string of a derivative request, parsed and bounded.
 *
 * The signature already proves the query is one this application issued, so
 * this is not the line of defence against a hostile visitor — it is the one
 * against an honest caller asking for something the server should not do (a
 * 60 000 px side, a quality of 400). Every problem is collected, so a form
 * shows them all at once.
 */
final readonly class TransformRequestDTO
{
    private const FITS = [
        'cover'   => ResizeMode::Cover,
        'contain' => ResizeMode::Contain,
        'stretch' => ResizeMode::Stretch,
        'smart'   => ResizeMode::Smart,
    ];

    private const FORMATS = [
        'jpg'  => ImageFormat::Jpeg,
        'jpeg' => ImageFormat::Jpeg,
        'png'  => ImageFormat::Png,
        'webp' => ImageFormat::Webp,
        'avif' => ImageFormat::Avif,
    ];

    private function __construct(public TransformSpec $spec) {}

    /** @throws ValidationException */
    public static function fromRequest(Request $request): self
    {
        $max    = max(1, (int) image_config('transform_max_dimension', 4096));
        $errors = [];

        $width  = self::dimension($request, 'w', $max, $errors);
        $height = self::dimension($request, 'h', $max, $errors);

        $fit = self::FITS[strtolower(self::text($request, 'fit', 'cover', $errors))] ?? null;
        if ($fit === null) {
            $errors['fit'] = image_trans('transform.fit', 'fit must be one of: :allowed.', ['allowed' => implode(', ', array_keys(self::FITS))]);
        }

        $fallback = self::FORMATS[strtolower((string) image_config('default_format', 'webp'))] ?? ImageFormat::Webp;
        $format   = self::FORMATS[strtolower(self::text($request, 'fmt', '', $errors))] ?? null;
        if ($format === null && self::text($request, 'fmt', '', $errors) !== '') {
            $errors['fmt'] = image_trans('transform.fmt', 'fmt must be one of: :allowed.', ['allowed' => implode(', ', array_keys(self::FORMATS))]);
        }

        $quality = self::quality($request, $errors);

        $version = self::text($request, 'v', '', $errors);
        if (preg_match('/^[A-Za-z0-9._-]{0,64}$/D', $version) !== 1) {
            $errors['v'] = image_trans('transform.v', 'v must be at most 64 characters of letters, digits, ".", "_" or "-".');
        }

        if ($errors !== []) {
            throw new ValidationException($errors, image_trans('transform.invalid', 'The image options are not valid.'));
        }

        return new self(new TransformSpec($width, $height, $fit ?? ResizeMode::Cover, $format ?? $fallback, $quality, $version));
    }

    /** @param array<string, string> $errors */
    private static function dimension(Request $request, string $key, int $max, array &$errors): ?int
    {
        $raw = self::text($request, $key, '', $errors);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^[0-9]{1,6}$/D', $raw) !== 1 || (int) $raw < 1 || (int) $raw > $max) {
            $errors[$key] = image_trans('transform.dimension', ':key must be a whole number from 1 to :max.', ['key' => $key, 'max' => $max]);

            return null;
        }

        return (int) $raw;
    }

    /** @param array<string, string> $errors */
    private static function quality(Request $request, array &$errors): int
    {
        $default = max(1, min(100, (int) image_config('quality', 82)));
        $raw     = self::text($request, 'q', '', $errors);
        if ($raw === '') {
            return $default;
        }
        if (preg_match('/^[0-9]{1,3}$/D', $raw) !== 1 || (int) $raw < 1 || (int) $raw > 100) {
            $errors['q'] = image_trans('transform.quality', 'q must be a whole number from 1 to 100.');

            return $default;
        }

        return (int) $raw;
    }

    /**
     * A query value as a string. `?w[]=1` arrives as an array, which would be
     * a TypeError further down; it is reported against the parameter instead.
     *
     * @param array<string, string> $errors
     */
    private static function text(Request $request, string $key, string $default, array &$errors): string
    {
        $value = $request->query($key, $default);
        if (is_array($value)) {
            $errors[$key] = image_trans('transform.scalar', ':key must be a single value.', ['key' => $key]);

            return $default;
        }

        return trim((string) $value);
    }
}
