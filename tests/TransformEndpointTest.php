<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Image;

use AlfacodeTeam\Ground\GroundResponse;
use AlfacodeTeam\Ground\PluginGround;
use AlfacodeTeam\Ground\PluginGroundTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Plugins\I18n\Provider as I18nProvider;
use Plugins\Image\Provider;
use Plugins\SecurityFilters\Provider as SecurityFiltersProvider;
use Tests\Unit\Plugins\Image\Support\SubjectImages;

/**
 * The signed derivative endpoint, through the REAL kernel: BootPipeline, route
 * compiler, route filters and HttpPipeline, with the real `signed` filter from
 * SecurityFilters (PluginGround::realFilters() — a stubbed filter would pass a
 * request it had never looked at, which would make every refusal test below
 * vacuous).
 *
 * A controller called directly would skip the filter, and the filter is the
 * whole feature: unsigned means anyone can make this server render ten thousand
 * variants of a picture.
 */
#[CoversNothing]
final class TransformEndpointTest extends PluginGroundTestCase
{
    protected function plugin(): string
    {
        return Provider::class;
    }

    protected function dependencies(): array
    {
        return [SecurityFiltersProvider::class, I18nProvider::class];
    }

    protected function configure(PluginGround $ground): PluginGround
    {
        // The signing key is APP_KEY; the ground seeds a fixed one.
        return $ground->realFilters();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->ground()->storage()->store(SubjectImages::jpeg(0.22, 0.30, 6), 'photo.jpg', 'uploads/2026');
    }

    /** GET a URL exactly as image_url() produced it. */
    private function fetch(string $url, array $headers = []): GroundResponse
    {
        [$path, $query] = array_pad(explode('?', $url, 2), 2, '');
        parse_str($query, $params);

        return $this->ground()->get($path, $params, $headers);
    }

    private function signed(array $options, ?int $expiresIn = null, string $path = 'uploads/2026/photo.jpg'): string
    {
        $this->ground(); // booted: the route-name manifest exists

        return image_url($path, $options, $expiresIn);
    }

    public function test_the_route_compiled_with_its_filter_and_a_typed_path(): void
    {
        self::assertTrue($this->ground()->hasRoute('GET', '/img/{path:path}'));
        self::assertSame([], $this->ground()->stubbedFilters(), 'signed is the real filter, not a stand-in');
    }

    public function test_both_published_contracts_resolve_in_the_plugins_scope(): void
    {
        self::assertInstanceOf(\Plugins\Image\API\Contracts\ImageProcessorContract::class, $this->ground()->service(\Plugins\Image\API\Contracts\ImageProcessorContract::class));
        self::assertInstanceOf(\Plugins\Image\API\Contracts\ImageTransformContract::class, $this->ground()->service(\Plugins\Image\API\Contracts\ImageTransformContract::class));
    }

    public function test_the_plugin_refuses_to_boot_without_the_plugin_that_publishes_the_signed_filter(): void
    {
        // Booting WITHOUT SecurityFilters: nothing publishes `signed`, and the
        // route must not be served unprotected. requiresFilters makes the boot
        // fail by naming the filter rather than leaving a route nobody guards.
        $this->expectException(\Throwable::class);
        $this->expectExceptionMessageMatches('/declares requiresFilters \[signed\]/');

        PluginGround::for(Provider::class)->realFilters()->boot();
    }

    public function test_a_signed_url_returns_the_derivative(): void
    {
        $response = $this->fetch($this->signed(['w' => 120, 'h' => 80, 'fit' => 'smart', 'fmt' => 'webp']));

        $this->assertOk($response);
        self::assertSame('image/webp', $response->header('Content-Type'));
        self::assertSame([120, 80, 'image/webp'], [...array_slice(getimagesizefromstring($response->body()), 0, 2), getimagesizefromstring($response->body())['mime']]);
        self::assertSame('nosniff', $response->header('X-Content-Type-Options'));
        self::assertStringContainsString('max-age=604800', (string) $response->header('Cache-Control'));
    }

    public function test_each_output_format_is_served_as_that_format(): void
    {
        foreach (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'avif' => 'image/avif'] as $fmt => $mime) {
            $response = $this->fetch($this->signed(['w' => 90, 'fmt' => $fmt]));

            $this->assertOk($response, $fmt);
            self::assertSame($mime, $response->header('Content-Type'), $fmt);
            self::assertSame($mime, getimagesizefromstring($response->body())['mime'], "{$fmt} bytes");
        }
    }

    public function test_the_derivative_is_cached_on_storage_and_the_second_request_reads_it(): void
    {
        $url = $this->signed(['w' => 100]);
        $this->fetch($url);

        $derivatives = array_filter($this->ground()->storage()->paths(), static fn (string $p): bool => str_starts_with($p, 'derivatives/'));
        self::assertCount(1, $derivatives);

        $this->ground()->storage()->operations = [];
        $this->assertOk($this->fetch($url));
        self::assertNotContains('uploads/2026/photo.jpg', array_column($this->ground()->storage()->operations, 'path'));
    }

    // ── the signature: the reason this endpoint is safe to expose ────────────

    public function test_an_unsigned_request_is_refused_and_renders_nothing(): void
    {
        $response = $this->ground()->get('/img/uploads/2026/photo.jpg', ['w' => 100]);

        $this->assertStatus(403, $response);
        self::assertSame([], array_filter($this->ground()->storage()->paths(), static fn (string $p): bool => str_starts_with($p, 'derivatives/')), 'nothing was rendered or cached');
    }

    public function test_a_tampered_size_is_refused(): void
    {
        [$path, $query] = explode('?', $this->signed(['w' => 100]), 2);
        parse_str($query, $params);
        $params['w'] = 4000; // ask for more than was signed

        $this->assertStatus(403, $this->ground()->get($path, $params));
    }

    public function test_an_added_parameter_is_refused(): void
    {
        [$path, $query] = explode('?', $this->signed(['w' => 100]), 2);
        parse_str($query, $params);
        $params['h'] = 100;

        $this->assertStatus(403, $this->ground()->get($path, $params));
    }

    public function test_a_signature_does_not_transfer_to_another_image(): void
    {
        $this->ground()->storage()->store(SubjectImages::png(0.5, 0.5), 'secret.png', 'private');
        [, $query] = explode('?', $this->signed(['w' => 100]), 2);
        parse_str($query, $params);

        $this->assertStatus(403, $this->ground()->get('/img/private/secret.png', $params));
    }

    public function test_a_garbage_signature_is_refused(): void
    {
        $this->assertStatus(403, $this->ground()->get('/img/uploads/2026/photo.jpg', ['w' => 100, 'signature' => str_repeat('0', 64)]));
        $this->assertStatus(403, $this->ground()->get('/img/uploads/2026/photo.jpg', ['w' => 100, 'signature' => '']));
    }

    public function test_an_expired_url_is_refused_and_a_live_one_is_served(): void
    {
        $live = $this->signed(['w' => 100], expiresIn: 3600);
        $this->assertOk($this->fetch($live));

        $expired = $this->signed(['w' => 100], expiresIn: -10);
        $this->assertStatus(403, $this->fetch($expired));
    }

    public function test_extending_the_expiry_by_hand_is_refused(): void
    {
        [$path, $query] = explode('?', $this->signed(['w' => 100], expiresIn: -10), 2);
        parse_str($query, $params);
        $params['expires'] = time() + 86400;

        $this->assertStatus(403, $this->ground()->get($path, $params));
    }

    public function test_the_refusal_does_not_say_which_half_of_the_check_failed(): void
    {
        $unsigned = $this->ground()->get('/img/uploads/2026/photo.jpg', ['w' => 100]);
        [$path, $query] = explode('?', $this->signed(['w' => 100]), 2);
        parse_str($query, $params);
        $params['w'] = 5;
        $tampered = $this->ground()->get($path, $params);

        self::assertSame($unsigned->body(), $tampered->body());
    }

    // ── what happens once the signature is good ──────────────────────────────

    public function test_a_missing_source_is_a_404(): void
    {
        $this->assertStatus(404, $this->fetch($this->signed(['w' => 100], path: 'uploads/2026/gone.jpg')));
    }

    public function test_a_stored_file_that_is_not_an_image_is_a_422(): void
    {
        $this->ground()->storage()->store('<?php echo 1;', 'evil.jpg', 'uploads');

        $this->assertStatus(422, $this->fetch($this->signed(['w' => 100], path: 'uploads/evil.jpg')));
    }

    public function test_options_over_the_limit_are_a_422_naming_the_field(): void
    {
        $response = $this->fetch($this->signed(['w' => 99999, 'q' => 400, 'fmt' => 'gif', 'fit' => 'bogus']), ['Accept' => 'application/json']);

        $this->assertStatus(422, $response);
        foreach (['w', 'q', 'fmt', 'fit'] as $field) {
            self::assertArrayHasKey($field, $response->json()['error']['fields'] ?? [], $field);
        }
    }

    public function test_an_if_none_match_for_the_current_derivative_is_a_304_with_no_body(): void
    {
        $url   = $this->signed(['w' => 100]);
        $first = $this->fetch($url);
        $etag  = (string) $first->header('ETag');
        self::assertNotSame('', $etag);

        $again = $this->fetch($url, ['If-None-Match' => $etag]);

        $this->assertStatus(304, $again);
        self::assertSame('', $again->body());
        $this->assertStatus(200, $this->fetch($url, ['If-None-Match' => '"something-else"']));
    }

    public function test_a_path_that_climbs_out_of_storage_never_matches_the_route(): void
    {
        [, $query] = explode('?', $this->signed(['w' => 100]), 2);
        parse_str($query, $params);

        // Even holding a valid signature for some OTHER path, a traversal path is
        // a 404 from the router (the {path} type rejects ".."), not a read.
        $this->assertStatus(404, $this->ground()->get('/img/uploads/../../etc/passwd', $params));
        $this->assertStatus(404, $this->ground()->get('/img/..%2F..%2Fetc%2Fpasswd', $params));
    }

    public function test_url_generation_is_the_kernels_and_validates_the_path(): void
    {
        $url = $this->signed(['w' => 100, 'fmt' => 'webp']);

        self::assertMatchesRegularExpression('~^/img/.+\?w=100&fmt=webp&signature=[0-9a-f]{64}$~', $url);
    }
}
