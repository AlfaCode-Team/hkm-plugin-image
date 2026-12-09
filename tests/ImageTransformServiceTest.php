<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Image;

use AlfacodeTeam\Ground\Fakes\FakeStorage;
use AlfacodeTeam\Ground\Fakes\FakeLogger;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\StoragePort;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\Image\Application\Exceptions\SourceNotFoundException;
use Plugins\Image\Application\Exceptions\UnprocessableSourceException;
use Plugins\Image\Application\Services\DerivativeRenderer;
use Plugins\Image\Application\Services\FocalPointDetector;
use Plugins\Image\Application\Services\ImageTransformService;
use Plugins\Image\Domain\ValueObjects\ImageFormat;
use Plugins\Image\Domain\ValueObjects\ResizeMode;
use Plugins\Image\Domain\ValueObjects\TransformSpec;
use Plugins\Image\Infrastructure\Analysis\GdPixelGridReader;
use Plugins\Image\Infrastructure\Engines\GdImageEngine;
use Tests\Unit\Plugins\Image\Support\SubjectImages;

#[CoversClass(ImageTransformService::class)]
final class ImageTransformServiceTest extends TestCase
{
    private FakeStorage $storage;
    private FakeLogger $logger;

    protected function setUp(): void
    {
        $this->storage = new FakeStorage();
        $this->logger  = new FakeLogger();
        $this->storage->store(SubjectImages::jpeg(0.3, 0.4), 'photo.jpg', 'uploads');
    }

    private function service(?StoragePort $storage = null): ImageTransformService
    {
        $engine   = new GdImageEngine(90);
        $detector = new FocalPointDetector($engine, new GdPixelGridReader());

        return new ImageTransformService($storage ?? $this->storage, new DerivativeRenderer($engine, $detector), $detector, $this->logger, 'derivatives');
    }

    private static function spec(int $w = 100, string $version = ''): TransformSpec
    {
        return new TransformSpec($w, null, ResizeMode::Contain, ImageFormat::Webp, 80, $version);
    }

    public function test_the_first_request_renders_and_stores_the_second_is_served_from_storage(): void
    {
        $service = $this->service();

        $first = $service->transform('uploads/photo.jpg', self::spec());
        self::assertFalse($first->cached);
        self::assertSame('image/webp', getimagesizefromstring($first->contents)['mime']);

        $key = $service->cacheKey('uploads/photo.jpg', self::spec());
        self::assertTrue($this->storage->exists($key), 'the derivative is kept on StoragePort');
        self::assertStringStartsWith('derivatives/', $key);
        self::assertStringEndsWith('.webp', $key);

        $second = $service->transform('uploads/photo.jpg', self::spec());
        self::assertTrue($second->cached);
        self::assertSame($first->contents, $second->contents);
        self::assertSame($first->etag, $second->etag);
    }

    public function test_a_cache_hit_does_not_touch_the_source(): void
    {
        $service = $this->service();
        $service->transform('uploads/photo.jpg', self::spec());
        $this->storage->operations = [];

        $service->transform('uploads/photo.jpg', self::spec());

        self::assertNotContains('uploads/photo.jpg', array_column($this->storage->operations, 'path'), 'the original is not read again');
    }

    public function test_each_path_and_spec_is_its_own_cache_entry(): void
    {
        $service = $this->service();
        $keys = [
            $service->cacheKey('uploads/photo.jpg', self::spec(100)),
            $service->cacheKey('uploads/photo.jpg', self::spec(101)),
            $service->cacheKey('uploads/other.jpg', self::spec(100)),
            $service->cacheKey('uploads/photo.jpg', self::spec(100, 'v2')),
        ];

        self::assertCount(4, array_unique($keys));
        self::assertSame($keys[0], $service->cacheKey('uploads/photo.jpg', self::spec(100)), 'and the key is deterministic');
    }

    public function test_changing_the_version_tag_renders_again_after_the_source_is_replaced(): void
    {
        $service = $this->service();
        $old = $service->transform('uploads/photo.jpg', self::spec());

        $this->storage->store(SubjectImages::png(0.7, 0.7, 300, 200), 'photo.jpg', 'uploads'); // same path, new picture

        self::assertSame($old->contents, $service->transform('uploads/photo.jpg', self::spec())->contents, 'documented: same path + spec stays cached');
        $fresh = $service->transform('uploads/photo.jpg', self::spec(100, 'v2'));
        self::assertFalse($fresh->cached);
        self::assertNotSame($old->contents, $fresh->contents);
    }

    public function test_a_missing_source_is_a_404_and_nothing_is_cached(): void
    {
        try {
            $this->service()->transform('uploads/nope.jpg', self::spec());
            self::fail('expected SourceNotFoundException');
        } catch (SourceNotFoundException $e) {
            self::assertSame(404, $e->httpStatus());
        }

        self::assertCount(1, $this->storage->paths(), 'only the fixture is stored');
    }

    public function test_a_source_that_is_not_an_image_is_a_422_and_nothing_is_cached(): void
    {
        $this->storage->store('<?php echo 1;', 'script.jpg', 'uploads');

        try {
            $this->service()->transform('uploads/script.jpg', self::spec());
            self::fail('expected UnprocessableSourceException');
        } catch (UnprocessableSourceException $e) {
            self::assertSame(422, $e->httpStatus());
        }

        self::assertCount(2, $this->storage->paths());
    }

    public function test_a_storage_that_cannot_be_written_still_serves_the_image(): void
    {
        $service = $this->service(new class ($this->storage) implements StoragePort {
            public function __construct(private readonly FakeStorage $inner) {}
            public function store(string $contents, string $filename, string $path = '', string $visibility = 'private'): string { throw new \RuntimeException('disk full'); }
            public function storeStream($resource, string $filename, string $path = '', string $visibility = 'private'): string { throw new \RuntimeException('disk full'); }
            public function get(string $path): string { return $this->inner->get($path); }
            public function readStream(string $path) { return $this->inner->readStream($path); }
            public function temporaryUrl(string $path, int $expiresInSeconds = 3600): string { return ''; }
            public function exists(string $path): bool { return $this->inner->exists($path); }
            public function delete(string $path): bool { return false; }
        });

        $out = $service->transform('uploads/photo.jpg', self::spec());

        self::assertSame('image/webp', getimagesizefromstring($out->contents)['mime']);
        self::assertNotEmpty($this->logger->records, 'the failed write was logged');
    }

    public function test_an_unreadable_cache_entry_is_a_miss_not_an_error(): void
    {
        $service = $this->service();
        $key     = $service->cacheKey('uploads/photo.jpg', self::spec());
        $this->storage->store('', basename($key), dirname($key)); // a truncated entry

        $out = $service->transform('uploads/photo.jpg', self::spec());

        self::assertFalse($out->cached);
        self::assertSame('image/webp', getimagesizefromstring($out->contents)['mime']);
    }

    public function test_the_focal_point_is_exposed_for_callers_that_want_to_store_it(): void
    {
        $focal = $this->service()->focalPoint(SubjectImages::jpeg(0.22, 0.30, 6));

        self::assertEqualsWithDelta(0.22, $focal->x, 0.09);
        self::assertEqualsWithDelta(0.30, $focal->y, 0.09);
    }
}
