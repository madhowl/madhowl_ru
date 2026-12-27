<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Нормализует путь запроса для журнала 404 и правил редиректов.
 */
final class PathNormalizer
{
    private const array STATIC_EXTENSIONS = [
        'css',
        'js',
        'mjs',
        'map',
        'png',
        'jpg',
        'jpeg',
        'gif',
        'webp',
        'avif',
        'svg',
        'ico',
        'woff',
        'woff2',
        'ttf',
        'otf',
        'eot',
        'mp4',
        'webm',
        'mp3',
        'ogg',
        'wav',
        'pdf',
        'zip',
        'gz',
        'tar',
        'rar',
        '7z',
    ];

    private const array STATIC_PREFIXES = [
        '/assets/',
        '/images/',
        '/uploads/',
        '/static/',
    ];

    public static function normalize(string $path): string
    {
        $path = preg_replace('/[\x00-\x1F\x7F]/', '', $path) ?? '';
        $path = str_replace('\\', '/', $path);

        if ($path === '') {
            return '/';
        }

        if ($path[0] !== '/') {
            $path = '/' . $path;
        }

        $path = preg_replace('#/+#', '/', $path) ?? '/';

        if ($path !== '/') {
            $path = rtrim($path, '/');

            if ($path === '') {
                $path = '/';
            }
        }

        return $path;
    }

    public static function isStaticAsset(string $path): bool
    {
        $path = strtolower(self::normalize($path));

        if ($path === '/favicon.ico' || str_starts_with($path, '/favicon.')) {
            return true;
        }

        foreach (self::STATIC_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);

        return $extension !== '' && in_array($extension, self::STATIC_EXTENSIONS, true);
    }
}
