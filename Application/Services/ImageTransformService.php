<?php

declare(strict_types=1);

namespace Plugins\Image\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\FrameworkException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\LoggerPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\StoragePort;
use Plugins\Image\API\Contracts\ImageTransformContract;
use Plugins\Image\Application\Exceptions\SourceNotFoundException;
use Plugins\Image\Application\Exceptions\UnprocessableSourceException;
use Plugins\Image\Domain\ValueObjects\FocalPoint;
use Plugins\Image\Domain\ValueObjects\TransformedImage;
use Plugins\Image\Domain\ValueObjects\TransformSpec;

/**
 * Renders a derivative once per (path, spec) and keeps it on StoragePort.
 *
 * Read-only as far as domain state goes — nothing here touches a database, so
 * there is no transaction and no event, and the "authorisation" is the signed
 * URL the route demands before this is ever reached. The only write is the
 * derivative cache, and it is idempotent: two requests racing to render the same
 * derivative both write identical bytes to the same key (StoragePort writes are
 * atomic), so there is no lock and nothing to get wrong.
 *
 * STALENESS. The key is derived from the path and the spec and NOT from the
 * source's bytes: StoragePort has no mtime or etag to ask for, and hashing the
 * source on every request would mean reading it on every request, which is the
 * cost the cache exists to avoid. So a source overwritten AT THE SAME PATH keeps
 * serving the old derivative. Change the `v` of the spec (it is part of the key
 * and of the signature) or store the new image under a new path.
 */
final class ImageTransformService implements ImageTransformContract
{
    public function __construct(
        private readonly StoragePort $storage,
        private readonly DerivativeRenderer $renderer,
        private readonly FocalPointDetector $detector,
        private readonly ?LoggerPort $logger = null,
        private readonly string $cachePrefix = 'derivatives',
    ) {}

    public function transform(string $sourcePath, TransformSpec $spec): TransformedImage
    {
        $key  = $this->cacheKey($sourcePath, $spec);
        $etag = '"' . substr(basename($key, '.' . $spec->format->extension()), 0, 32) . '"';

        $hit = $this->readCached($key);
        if ($hit !== null) {
            return new TransformedImage($hit, $spec->format, $etag, true);
        }

        if (!$this->storage->exists($sourcePath)) {
            throw new SourceNotFoundException('image.transform.source_not_found', layer: 'service.image', context: ['path' => $sourcePath]);
        }

        try {
            $source = $this->storage->get($sourcePath);
            $bytes  = $this->renderer->render($source, $spec);
        } catch (\DomainException $e) {
            throw new UnprocessableSourceException('image.transform.unprocessable', layer: 'service.image', context: ['path' => $sourcePath], previous: $e);
        } catch (FrameworkException $e) {
            throw $e; // an engine failure (GatewayException) is not the caller's fault; ErrorStage maps it
        } catch (\RuntimeException $e) {
            // StoragePort adapters signal an unreadable or over-limit file with
            // a plain RuntimeException.
            throw new UnprocessableSourceException('image.transform.unreadable', layer: 'service.image', context: ['path' => $sourcePath], previous: $e);
        }

        $this->writeCached($key, $bytes);

        return new TransformedImage($bytes, $spec->format, $etag, false);
    }

    public function cacheKey(string $sourcePath, TransformSpec $spec): string
    {
        return trim($this->cachePrefix, '/') . '/'
            . hash('sha256', $sourcePath . "\0" . $spec->canonical())
            . '.' . $spec->format->extension();
    }

    public function focalPoint(string $contents): FocalPoint
    {
        return $this->detector->analyse($contents)->focal;
    }

    /** A cache that cannot be read is a cache miss, never an error: the render below can still answer. */
    private function readCached(string $key): ?string
    {
        try {
            if (!$this->storage->exists($key)) {
                return null;
            }
            $bytes = $this->storage->get($key);

            return $bytes === '' ? null : $bytes;
        } catch (\Throwable $e) {
            $this->logger?->warning('image.derivative.cache_read_failed', ['key' => $key, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Failing to remember the derivative must not fail the request that already has it. */
    private function writeCached(string $key, string $bytes): void
    {
        try {
            $this->storage->store($bytes, basename($key), dirname($key));
        } catch (\Throwable $e) {
            $this->logger?->warning('image.derivative.cache_write_failed', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }
}
