<?php

declare(strict_types=1);

namespace Nolviko\Core\View;

/**
 * Theme API 1.1 (2026-12-06): an SVG file in a theme is data, never code. It must be a plain `<svg>` document without
 * scripts, event handlers, embedded documents, entities or references outside itself (only `#id` links and
 * `url(#id)` are allowed). Served files also carry a sandbox CSP (ThemeFileHandler).
 */
final class ThemeSvg
{
    private const FORBIDDEN = [
        '~<!(?:DOCTYPE|ENTITY)~i',
        '~<\s*(?:script|foreignObject|iframe|embed|object|audio|video|animate|set)\b~i',
        '~\son[a-z]+\s*=~i',
        '~(?:xlink:)?href\s*=\s*["\']?+\s*+(?!#)~i',
        '~url\s*\(\s*["\']?+\s*+(?!#)~i',
        '~javascript:|@import~i',
    ];

    public static function check(string $svg): void
    {
        if (
            strlen($svg) > 262144 || !mb_check_encoding($svg, 'UTF-8') || str_contains($svg, "\0")
            || preg_match('~^\s*(?:<\?xml[^>]*\?>\s*)?(?:<!--.*?-->\s*)*<svg[\s>/]~s', $svg) !== 1
        ) {
            throw new TemplateException('theme_svg_invalid');
        }
        foreach (self::FORBIDDEN as $pattern) {
            if (preg_match($pattern, $svg) === 1) {
                throw new TemplateException('theme_svg_invalid');
            }
        }
    }
}
