<?php

declare(strict_types=1);

if (!function_exists('image_config')) {
    /**
     * Read the image processing configuration (config/image.php).
     *
     *   image_config();                 // full array
     *   image_config('driver');         // 'gd' | 'imagick' | 'auto'
     *   image_config('quality');
     *   image_config('local.root', '/tmp')   // value, or fallback if absent
     *
     * Backed by the compiled config manifest, so a project's
     * projects/<name>/config/image.php is DEEP-MERGED over the plugin default.
     *
     * @return mixed the whole config array, or a single (dotted) key's value
     */
    function image_config(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            $all = function_exists('config') ? config('image') : null;

            return is_array($all) && $all !== [] ? $all : image_config_fallback();
        }

        if (function_exists('config')) {
            $value = config('image.' . $key, $sentinel = new stdClass());
            if ($value !== $sentinel) {
                return $value;
            }
        }

        // No manifest compiled (e.g. a unit test that never ran the BootPipeline).
        $config = image_config_fallback();
        foreach (explode('.', $key) as $segment) {
            if (!is_array($config) || !array_key_exists($segment, $config)) {
                return $default;
            }
            $config = $config[$segment];
        }

        return $config;
    }
}

if (!function_exists('image_config_fallback')) {
    /**
     * The plugin's shipped defaults, used only when no config manifest exists.
     *
     * @return array<string, mixed>
     */
    function image_config_fallback(): array
    {
        static $config = null;

        if ($config === null) {
            $loaded = require __DIR__ . '/../config/image.php';
            $config = is_array($loaded) ? $loaded : [];
        }

        return $config;
    }
}

if (!function_exists('image_variant_presets')) {
    /**
     * Parse "name:width,name:width" into ['name' => width, ...] — the shape
     * ImageProcessorContract::variants() expects. A "name:WxH" entry becomes
     * a [W, H] box (fit inside it, either orientation). Defaults to the
     * IMAGE_VARIANT_PRESETS config value when $spec is omitted.
     *
     * @return array<string, int|array{0: int, 1: int}>
     */
    function image_variant_presets(?string $spec = null): array
    {
        $spec ??= (string) image_config('variant_presets', '');

        $presets = [];
        foreach (explode(',', $spec) as $entry) {
            $entry = trim($entry);
            if ($entry === '' || !str_contains($entry, ':')) {
                continue;
            }
            [$name, $size] = explode(':', $entry, 2);
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            if (preg_match('/^\s*(\d+)\s*x\s*(\d+)\s*$/i', $size, $box) === 1) {
                if ((int) $box[1] > 0 && (int) $box[2] > 0) {
                    $presets[$name] = [(int) $box[1], (int) $box[2]];
                }
                continue;
            }
            $width = (int) trim($size);
            if ($width > 0) {
                $presets[$name] = $width;
            }
        }

        return $presets;
    }
}

if (!function_exists('image_allowed_mime_types')) {
    /**
     * Parse a comma-separated MIME list (default: IMAGE_ALLOWED_MIME) into
     * the list validate() expects.
     *
     * @return list<string>
     */
    function image_allowed_mime_types(?string $spec = null): array
    {
        $spec ??= (string) image_config('allowed_mime_types', '');

        $list = array_filter(array_map(trim(...), explode(',', $spec)), static fn(string $m): bool => $m !== '');

        return array_values($list);
    }
}

if (!function_exists('image_trans')) {
    /**
     * Translate a string of this plugin, or say it in English when no
     * translator is bound.
     *
     * trans_or() lives in the I18n plugin, which this plugin does not require:
     * on a project without it, calling trans_or() directly would be a fatal
     * "undefined function" in the middle of an error response. So this asks for
     * it only when it exists and otherwise substitutes :placeholders into the
     * English default itself — the catalogue can then only ever improve the
     * output.
     *
     * @param array<string, string|int|float> $replace
     */
    function image_trans(string $key, string $default, array $replace = []): string
    {
        if (function_exists('trans_or')) {
            return trans_or('image::' . $key, $default, $replace);
        }

        $pairs = [];
        foreach ($replace as $name => $value) {
            $pairs[':' . $name] = (string) $value;
        }

        return strtr($default, $pairs);
    }
}

if (!function_exists('image_url')) {
    /**
     * A SIGNED URL for a derivative of a stored image (the route
     * `image.transform`, enforced by the `signed` filter).
     *
     *   image_url('uploads/2026/photo.jpg', ['w' => 320, 'h' => 320, 'fit' => 'smart', 'fmt' => 'webp']);
     *   image_url('uploads/2026/photo.jpg', ['w' => 640], expiresIn: 3600);
     *
     * Every option is part of the signature: changing one in the browser
     * invalidates the URL, which is what stops a visitor asking this server for
     * ten thousand sizes. Options: w, h, fit (cover|contain|stretch|smart),
     * fmt (jpg|png|webp|avif), q (1-100), v (cache-busting tag).
     *
     * Without $expiresIn the URL never expires, so it can be cached forever by a
     * CDN — the usual choice for an <img>. Give one for a link you hand out.
     *
     * @param array<string, string|int> $options
     */
    function image_url(string $path, array $options = [], ?int $expiresIn = null, bool $absolute = false): string
    {
        return \AlfacodeTeam\PhpServicePlatform\Kernel\Routing\UrlGenerator::fromManifest((string) (env('APP_URL') ?: ''))
            ->signedRoute('image.transform', ['path' => ltrim($path, '/')] + $options, $expiresIn, $absolute);
    }
}
