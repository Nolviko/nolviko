<?php

declare(strict_types=1);

namespace Nolviko\Core\View;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Bounded source inventory shared by build/export; symlinks and non-theme executable files fail closed. */
final class ThemeFiles
{
    public static function read(string $directory): array
    {
        if (!is_dir($directory) || is_link($directory)) {
            throw new TemplateException('theme_path_invalid');
        }
        $files = [];
        $bytes = 0;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
            $directory,
            RecursiveDirectoryIterator::SKIP_DOTS,
        ));
        foreach ($iterator as $entry) {
            if ($entry->isLink() || !$entry->isFile()) {
                throw new TemplateException('theme_path_invalid');
            }
            $file = ThemeCatalog::contained($directory, $entry->getPathname());
            $name = str_replace('\\', '/', substr($file, strlen((string) realpath($directory)) + 1));
            if (basename($name) === '.htaccess') {
                continue;
            }
            self::assertName($name);
            if (
                count($files) >= 300 || $entry->getSize() > self::limit($name)
                || ($bytes += $entry->getSize()) > 8388608
            ) {
                throw new TemplateException('theme_package_limit');
            }
            $body = file_get_contents($file);
            if (!is_string($body)) {
                throw new TemplateException('theme_file_invalid');
            }
            self::assertBody($name, $body);
            $files[$name] = $body;
        }
        ksort($files);
        return $files;
    }

    public static function assertName(string $name): void
    {
        if (
            $name === 'theme.json' || $name === 'tokens.json'
            || (str_starts_with($name, 'views/') && ThemeManifest::templateName(substr($name, 6)))
            || preg_match('~^assets/[a-z][a-z0-9.-]{0,79}\.(css|js|woff2|webp|png|jpg|svg)$~D', $name) === 1
            || preg_match('~^translations/(en|tr)\.json$~D', $name) === 1
        ) {
            if (!str_contains($name, '..')) {
                return;
            }
        }
        throw new TemplateException('theme_path_invalid');
    }

    public static function core(string $views): array
    {
        // Reuse the same traversal limits by treating core templates as a views-only tree.
        $files = [];
        $bytes = 0;
        foreach (
            new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                $views,
                RecursiveDirectoryIterator::SKIP_DOTS,
            )) as $entry
        ) {
            if ($entry->isLink()) {
                throw new TemplateException('theme_path_invalid');
            }
            if (!$entry->isFile() || basename($entry->getPathname()) === '.htaccess') {
                continue;
            }
            $file = ThemeCatalog::contained($views, $entry->getPathname());
            $name = str_replace('\\', '/', substr($file, strlen((string) realpath($views)) + 1));
            if (
                !ThemeManifest::templateName($name) || count($files) >= 300 || $entry->getSize() > 262144
                || ($bytes += $entry->getSize()) > 8388608
            ) {
                throw new TemplateException('theme_package_limit');
            }
            $files[$name] = (string) file_get_contents($file);
        }
        ksort($files);
        return $files;
    }

    /**
     * Binary bytes (fonts, images) enter the hash base64-encoded behind a NUL marker, so text-only trees keep the
     * exact hash they had before theme API 1.1 and published builds stay current.
     */
    public static function fingerprint(array $files): string
    {
        ksort($files);
        return hash('sha256', json_encode(self::hashable($files), JSON_THROW_ON_ERROR));
    }

    /** Theme API 1.1: fonts and images, served as files by content hash instead of being inlined in pages. */
    public static function isBinary(string $name): bool
    {
        return preg_match('~^assets/[a-z][a-z0-9.-]{0,79}\.(woff2|webp|png|jpg|svg)$~D', $name) === 1;
    }

    /** Size, encoding and file signature of one theme file; SVG is checked as data (ThemeSvg). */
    public static function assertBody(string $name, string $body): void
    {
        if (strlen($body) > self::limit($name)) {
            throw new TemplateException('theme_package_limit');
        }
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $valid = match ($extension) {
            'woff2' => str_starts_with($body, 'wOF2'),
            'png' => str_starts_with($body, "\x89PNG\r\n\x1a\n"),
            'jpg' => str_starts_with($body, "\xFF\xD8\xFF"),
            'webp' => str_starts_with($body, 'RIFF') && substr($body, 8, 4) === 'WEBP',
            default => mb_check_encoding($body, 'UTF-8'),
        };
        if (!$valid) {
            throw new TemplateException('theme_file_invalid');
        }
        if ($extension === 'svg') {
            ThemeSvg::check($body);
        }
    }

    /** Bytes allowed for one file: 512 KiB for fonts and raster images, 256 KiB for text. */
    public static function limit(string $name): int
    {
        return self::isBinary($name) && !str_ends_with($name, '.svg') ? 524288 : 262144;
    }

    private static function hashable(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_check_encoding($value, 'UTF-8') ? $value : "\0b64:" . base64_encode($value);
        }

        return is_array($value) ? array_map(self::hashable(...), $value) : $value;
    }
}
