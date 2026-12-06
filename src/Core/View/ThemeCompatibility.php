<?php

declare(strict_types=1);

namespace Nolviko\Core\View;

/** Escaped before/after lines, not executable HTML; upstream mismatches are explicit publish blockers. */
final class ThemeCompatibility
{
    public static function report(ThemeManifest $manifest, array $files, array $core): array
    {
        $rows = [];
        foreach ($files as $name => $body) {
            if (!str_starts_with($name, 'views/')) {
                continue;
            }
            $template = substr($name, 6);
            $upstream = $core[$template] ?? '';
            $recorded = $manifest->data['upstream'][$template] ?? null;
            // Theme API 1.1: blocks added to a core template do not change it for a theme that recorded the template
            // before them (ThemeBlocks::strip).
            $status = $recorded === null ? 'untracked' : (hash_equals($recorded, hash('sha256', $upstream))
                || hash_equals($recorded, hash('sha256', ThemeBlocks::strip($upstream))) ? 'compatible' : 'changed');
            $rows[] = ['template' => $template, 'status' => $status,
                'upstream' => mb_substr($upstream, 0, 12000), 'override' => mb_substr($body, 0, 12000)];
        }
        return $rows;
    }

    /** The installed release version (`config/release-compatibility.json`), or null in a source checkout. */
    public static function coreVersion(string $root): ?string
    {
        $file = $root . '/config/release-compatibility.json';
        $data = is_file($file) && !is_link($file) ? json_decode((string) file_get_contents($file), true, 4) : null;

        return is_array($data) && is_string($data['version'] ?? null) ? $data['version'] : null;
    }
}
