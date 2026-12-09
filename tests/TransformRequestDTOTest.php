<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Image;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ValidationException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plugins\Image\Application\DTO\TransformRequestDTO;
use Plugins\Image\Domain\ValueObjects\ImageFormat;
use Plugins\Image\Domain\ValueObjects\ResizeMode;

#[CoversClass(TransformRequestDTO::class)]
final class TransformRequestDTOTest extends TestCase
{
    private static function dto(array $query): TransformRequestDTO
    {
        return TransformRequestDTO::fromRequest(Request::build('GET', '/img/x.jpg', query: $query));
    }

    public function test_defaults_come_from_the_plugin_config(): void
    {
        $spec = self::dto([])->spec;

        self::assertNull($spec->width);
        self::assertNull($spec->height);
        self::assertSame(ImageFormat::Webp, $spec->format);
        self::assertSame(82, $spec->quality);
    }

    public function test_every_option_is_read(): void
    {
        $spec = self::dto(['w' => '320', 'h' => '200', 'fit' => 'Smart', 'fmt' => 'jpg', 'q' => '60', 'v' => 'rev-3'])->spec;

        self::assertSame([320, 200, ResizeMode::Smart, ImageFormat::Jpeg, 60, 'rev-3'], [$spec->width, $spec->height, $spec->fit, $spec->format, $spec->quality, $spec->version]);
    }

    public function test_unknown_parameters_are_ignored(): void
    {
        self::assertSame(self::dto(['w' => '10'])->spec->canonical(), self::dto(['w' => '10', 'utm_source' => 'x'])->spec->canonical());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badInput(): iterable
    {
        yield 'zero width'        => [['w' => '0'], 'w'];
        yield 'negative height'   => [['h' => '-5'], 'h'];
        yield 'not a number'      => [['w' => 'wide'], 'w'];
        yield 'a float'           => [['w' => '1.5'], 'w'];
        yield 'over the cap'      => [['w' => '4097'], 'w'];
        yield 'huge'              => [['h' => '99999999999'], 'h'];
        yield 'array value'       => [['w' => ['1', '2']], 'w'];
        yield 'unknown fit'       => [['fit' => 'crop-it'], 'fit'];
        yield 'gif output'        => [['fmt' => 'gif'], 'fmt'];
        yield 'unknown format'    => [['fmt' => 'tiff'], 'fmt'];
        yield 'quality zero'      => [['q' => '0'], 'q'];
        yield 'quality 101'       => [['q' => '101'], 'q'];
        yield 'version with slash' => [['v' => 'a/b'], 'v'];
        yield 'version too long'  => [['v' => str_repeat('a', 65)], 'v'];
    }

    #[DataProvider('badInput')]
    public function test_bad_input_is_a_validation_error_on_that_field(array $query, string $field): void
    {
        try {
            self::dto($query);
            self::fail('expected a ValidationException');
        } catch (ValidationException $e) {
            self::assertArrayHasKey($field, $e->errors);
        }
    }

    public function test_the_boundary_values_are_accepted(): void
    {
        $spec = self::dto(['w' => '4096', 'h' => '1', 'q' => '100', 'v' => str_repeat('a', 64)])->spec;

        self::assertSame([4096, 1, 100], [$spec->width, $spec->height, $spec->quality]);
    }

    public function test_every_problem_is_reported_at_once(): void
    {
        try {
            self::dto(['w' => '0', 'q' => '999', 'fit' => 'x']);
            self::fail('expected a ValidationException');
        } catch (ValidationException $e) {
            self::assertEqualsCanonicalizing(['w', 'q', 'fit'], array_keys($e->errors));
        }
    }
}
