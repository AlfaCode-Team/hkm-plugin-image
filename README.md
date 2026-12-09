# hkm-plugin-image

> HKM Kernel plugin — provides **`image.processing`**.
> Part of the [HKM Kernel](https://github.com/AlfaCode-Team/hkm-kernel) Gated Demand Architecture framework.

[![License: MIT](https://img.shields.io/badge/License-MIT-green)](LICENSE)
![PHP](https://img.shields.io/badge/PHP-8.4%2B-777bb4)

## Install

```bash
composer require alfacode-team/hkm-plugin-image
# or, from a project:
hkm plugins add image
```

## Capability

Provides `image.processing` over three engines — GD (default), Imagick
(optional, `ext-imagick`), and Vips (`IMAGE_DRIVER=vips`, via `jcupitt/vips` —
the library the 0.3 `ImageService` this plugin replaces actually used, and a
hard dependency of this package; it still needs the libvips shared library on
the host to actually run):

- resize (Cover / Contain / Stretch / Smart content-aware crop — Vips only)
- **signed derivative URLs** (`/img/{path}`): resize / crop / format / quality of a
  stored image, cached on `StoragePort` — see [Signed derivatives](#signed-derivatives-img)
- **focal-point smart crop** that works on every engine, with no model — see
  [Smart crop](#smart-crop)
- manual rectangle crop
- format conversion, responsive variant generation
- EXIF auto-orient, metadata stripping, upload validation
- blur, sharpen, pixelate, grayscale, brightness/contrast/saturation
- image and text watermarking (9-point gravity, opacity, margins)
- ThumbHash blur-up placeholder generation

This plugin has **no persistence of its own** — every method is a pure
byte-string transform, `string $contents` in, `string $contents` out. Pair it
with `storage.local` ([hkm-plugin-storage](https://github.com/AlfaCode-Team/hkm-plugin-storage))
to keep a result:

```php
$image   = $container->make(ImageProcessorContract::class);
$storage = $container->make(StoragePort::class);

$image->validate(
    $bytes,
    maxBytes: (int) image_config('max_bytes'),
    allowedMimeTypes: image_allowed_mime_types(),
);

$bytes = $image->watermarkText($bytes, '© 2026', Position::BottomRight, opacityPercent: 60);

foreach ($image->variants($bytes, image_variant_presets(), ImageFormat::Webp) as $name => $variant) {
    $storage->store($variant->contents, "{$name}.webp", "uploads/{$id}");
}

$placeholder = $image->placeholder($bytes); // ship alongside the URL for blur-up loading
```

A route or job that resolves `ImageProcessorContract` must declare
`"requires": ["image.processing"]` in its `module.json`.

A preset can be a width or a `[width, height]` box. A box is how "no side
longer than 2048" is said, since which side is longer depends on how the photo
was held:

```php
$image->variants($bytes, ['full' => [2048, 2048], 'card' => 480], ImageFormat::Webp, mode: ResizeMode::Contain);
// IMAGE_VARIANT_PRESETS="full:2048x2048,card:480"
```

## Signed derivatives (`/img/…`)

`GET /img/{path}` serves a derivative of an image already on `StoragePort`:
resize, crop, output format and quality. **The URL must be signed.** Unsigned,
anyone could ask this server for ten thousand sizes of one photograph — a denial
of service with a bandwidth bill attached — so the signature is the feature.

```php
// In a view or a service. Every option is part of the signature.
image_url('uploads/2026/photo.jpg', ['w' => 320, 'h' => 320, 'fit' => 'smart', 'fmt' => 'webp']);
// /img/uploads%2F2026%2Fphoto.jpg?w=320&h=320&fit=smart&fmt=webp&signature=9c1e…

image_url('uploads/2026/photo.jpg', ['w' => 640], expiresIn: 3600);   // a link you hand out
```

There is no signing code in this plugin. `image_url()` is the kernel's
`UrlGenerator::signedRoute()` and enforcement is the `signed` route filter that
`hkm-plugin-security-filters` publishes (HMAC-SHA256 over path and query, keyed
by `APP_KEY`, compared with `hash_equals`). The route declares
`"filters": ["signed"]` and the manifest declares `"requiresFilters": ["signed"]`,
so a project that loads this plugin **without** SecurityFilters fails its boot
naming the missing filter, instead of serving an unguarded endpoint.

| Option | Meaning | Default |
|---|---|---|
| `w`, `h` | pixels, `1` to `IMAGE_TRANSFORM_MAX_DIMENSION` | none |
| `fit` | `cover` (fill the box, crop the rest), `contain` (fit inside), `stretch` (exact), `smart` (cover, around the subject) | `cover` |
| `fmt` | `jpg`, `png`, `webp`, `avif` | `IMAGE_DEFAULT_FORMAT` |
| `q` | 1-100 | `IMAGE_QUALITY` |
| `v` | cache-busting tag, up to 64 of `A-Za-z0-9._-` | none |

- One dimension is a proportional resize and `fit` is ignored. Neither is a
  format/quality conversion at the original size.
- Nothing upscales except `stretch`: 4000 px asked of an 800 px source is 800.
- The output format is `fmt` or the configured default, **never the source's**:
  the cache key has to be known before the source is read.
- A bad option is a `422` naming the field; a missing source is `404`; a stored
  file that is not an image is `422`; an unsigned, tampered or expired URL is
  `403` with the same body whichever of those it was.
- The response carries `ETag` and `Cache-Control: public, max-age=
  IMAGE_TRANSFORM_CACHE_TTL`; `If-None-Match` gets a bodiless `304`.
- Every derivative is a fresh encode, so EXIF (GPS, camera serial) never reaches
  one. (Separately, `hkm-plugin-upload-guard` strips it from the ORIGINAL at
  upload, losslessly.)

| Env | Default | |
|---|---|---|
| `IMAGE_TRANSFORM_MAX_DIMENSION` | `4096` | longest side a URL may ask for |
| `IMAGE_TRANSFORM_CACHE_PREFIX` | `derivatives` | where derivatives live on `StoragePort` |
| `IMAGE_TRANSFORM_CACHE_TTL` | `604800` | `max-age`, seconds |

Resolve `ImageTransformContract` for the same thing from code
(`transform($path, $spec)`, `cacheKey()`, `focalPoint()`).

**Things to know before relying on it**

- **The cache key is the path plus the options, not the file's bytes.**
  `StoragePort` has no mtime to ask for, and hashing the source would mean
  reading it on every request. Overwrite a picture *at the same path* and the
  old derivative keeps being served until you change `v` (part of the key and of
  the signature) or store the new one under a new path. There is no purge by
  prefix, because `StoragePort` cannot list; `cacheKey()` gives the exact key to
  `delete()`.
- **Nothing evicts.** The cache is bounded by the number of distinct signed URLs
  your application issues, not by visitors, which is the point of signing. Set a
  lifecycle rule on the prefix if that is still too many.
- Two requests racing to render the same derivative both render it and write
  identical bytes to the same key (the local adapter writes atomically; S3 was not checked). No lock.
- Rotating `APP_KEY` invalidates every URL already printed into a page. The
  cached derivatives survive it; their keys do not involve the key.
- Plain `fit=cover` over a source SMALLER than the box is cut to the box's shape
  by GD but returned whole by libvips (measured; the engines differ and this
  predates the endpoint). `fit=smart` does its own geometry and is the same on
  both.

## Smart crop

`fit=smart` (and `ResizeMode::Smart`-style framing for any caller of
`ImageTransformContract::focalPoint()`) centres the crop on the subject instead
of the middle of the frame, so a portrait thumbnail keeps its head.

There is no model. `Domain\Support\SaliencyFinder` takes a 64-pixel thumbnail,
scores each cell by how far its colour is from the picture's average (catches a
plain-coloured subject on a plain background) plus its luminance gradient
(catches texture and detail), finds the window holding the most of that with a
summed-area table, and settles on the subject by a few rounds of mean-shift.
Transparent pixels count for nothing. A flat picture answers the centre.
It is pure PHP over plain integers, so it behaves identically on GD, Vips and
Imagick, and needs nothing but `ext-gd`, which is already required.

**Rotation.** Appwrite's Autogravity returns a focal point from a remote
detector and then `unrotate()`s it by the EXIF orientation, because the detector
looks at the upright picture and the cropper cuts the stored, sideways pixels —
two frames and a translation between them, invisible until a portrait is
beheaded. Here there is only one frame: the thumbnail is asked of the engine,
which applies the orientation while decoding (a promise the conformance tests
pin), and the crop is made by the same engine in the same upright frame. Nothing
is translated, so there is no `unrotate()` to get wrong. That is a deliberate
departure from "copy the rotation handling", and it is held to the same standard:
`FocalPointDetectorTest` stores a subject at a known upright position under all
**eight** EXIF orientations (Autogravity handles three; 2, 4, 5 and 7 are
mirrored) on GD and libvips, plus a picture of each shape, and asserts the point
and the upright size; `DerivativeRendererTest` asserts a smart crop of the same
files contains the subject and a centre crop of them does not.

The window is cut from a lossless intermediate scaled to the box, so a JPEG or
WebP source takes one lossy encode (the final one) rather than two, and the
intermediate is about the size of the answer rather than of the original.

Detection costs a decode of the source (about 30 ms for a 12-megapixel JPEG on
libvips, about 400 ms on GD, which cannot shrink on load) and is not cached
separately from the derivative.

## What every engine guarantees

Checked for all three engines by `tests/EngineConformanceTestCase.php`:

- **Upright.** Every method applies the EXIF orientation, because every output
  drops EXIF. A phone photo comes out of `convert()`, `crop()` or a filter the
  way it was taken, not sideways. `crop()` coordinates are relative to the
  upright picture, which is what a browser shows the person choosing them.
- **Any input format to any output format.** PNG-8 and GIF convert to WebP and
  AVIF with their transparency.
- **Transparency is kept** wherever the output format has it. In a JPEG it
  becomes white, not black.
- **Never a non-image.** Output that is not really the requested format is a
  `GatewayException`, never bytes for the caller to store.
- **Metadata is stripped**, GPS included.

Colour profiles are converted to sRGB by Vips (Display P3, CMYK with a
profile) and Imagick (CMYK). GD has no colour management, so a Display P3
photo comes out slightly duller through GD.

## Choosing an engine

| | GD (default) | Vips | Imagick |
|---|---|---|---|
| Needs | `ext-gd` | `ext-ffi` + libvips | `ext-imagick` |
| Large photos | decodes at full size, outside `memory_limit` | shrink-on-load for small sizes | `jpeg:size` hint for placeholders only |
| Peak memory, measured¹ | 180 MB / 275 MB | 160 MB / 185–225 MB | not measured |
| Colour profiles | ignored | converted to sRGB | CMYK converted |
| Animated WebP input | refused (GD cannot read it) | first frame | first frame |
| `ResizeMode::Smart` | same as Cover | content-aware | same as Cover |

¹ The whole PHP process making a 2048px WebP plus 160/480/1280 copies with one
`variants()` call: a 12-megapixel phone photo / an 8000×6000 JPEG, libvips 8.18
on macOS. Before any picture, GD's process is 35 MB and Vips' is 55 MB.
`VIPS_CONCURRENCY=1` lowers Vips by a further 10–20% and costs speed.

`IMAGE_DRIVER=auto` uses Vips when it can actually load, then Imagick, then GD.

### Running the Vips engine

1. Install libvips: `apt install libvips42` (Debian/Ubuntu) or `brew install vips`.
   In a project, also run `composer require jcupitt/vips`. `hkm plugins
   install` does not install a plugin's composer dependencies into the
   project, and the project's `vendor/` is where the classes are loaded from.
2. Allow FFI for the web SAPI. Set **`ffi.enable=true`** in the php.ini PHP-FPM
   reads. Many builds default to `ffi.enable=preload`, which allows FFI in the
   CLI only. With it, the test suite and every `hkm` command work while every
   web request fails on its first image.
3. Set `IMAGE_DRIVER=vips` (or `auto`) and restart PHP-FPM.

`Plugins\Image\Provider::vipsUnavailableReason()` returns why Vips cannot run
in the current process, or `null` when it can. With `IMAGE_DRIVER=vips` the
boot fails with that reason instead of failing later on the first image.

## Verified / not verified

Measured on this machine (PHP 8.5, libvips 8.18.7, ext-gd with WebP and AVIF,
**no ext-imagick**): `phpunit` is 390 tests, 842 assertions, 55 skipped — the 55
are the existing Imagick suites, which cannot run here.

- Verified by running it: every output format (`jpg`, `png`, `webp`, `avif`)
  comes back as that format at the requested size on GD and libvips; fit
  geometry; no upscaling; EXIF absent from derivatives; the focal point and the
  smart crop under all eight EXIF orientations on both engines; and, through the
  real BootPipeline, route compiler and the real `signed` filter
  (`PluginGround::realFilters()`), that an unsigned, tampered, extended-expiry,
  expired or other-image-signature request is `403` and renders nothing, a
  traversal path never matches the route, and a good URL is served, cached, and
  answered `304`.
- Each guard was broken one line at a time and the suite had to fail; every one
  did (one first needed a test it lacked: the flat-picture guard and the
  `nosniff` header).
- **Not verified:** Imagick (no extension here) — the detector and renderer use
  only the published contract, but they have not run on it. **A real browser, a
  real nginx and any CDN**: the signed URL carries the path as one
  percent-encoded segment (`uploads%2F2026%2Fphoto.jpg`, which is what the
  kernel's `UrlGenerator` emits) and the signature covers that exact text. The
  kernel resolves it correctly, but a front end that normalises `%2F` to `/`
  before the request reaches PHP would invalidate every URL. Check yours.
  **`ffi.enable=true` under FPM** (libvips works from the CLI here; the FPM
  restriction is the one already documented above). The S3 and local `StoragePort`
  adapters (the tests use the ground's in-memory one). **Anything about load**:
  no concurrency, no large-image memory test beyond a 4000x3000 photo.

## Documentation

- [Kernel guides](https://github.com/AlfaCode-Team/hkm-kernel/tree/main/docs/guides) — the framework contracts this plugin builds on.
- [docs/Image-Plugin-Usage-Guide.pdf](docs/Image-Plugin-Usage-Guide.pdf) — the full method reference, every example run against real GD/Imagick/Vips.
- [docs/Image-Upload-WordPress-Compression-Guide.pdf](docs/Image-Upload-WordPress-Compression-Guide.pdf) — file upload, base64/data-URI upload, WordPress-style sizes, and a measured compression guide.
- [CHANGELOG.md](CHANGELOG.md) — what changed in each release.

## License

MIT — see [LICENSE](LICENSE).
