<?php

declare(strict_types=1);

namespace Nolviko\Core\View;

use DOMDocument;
use DOMElement;

/**
 * Theme API 1.1 (2026-12-06): an SVG file in a theme is data, never code. It must be a plain `<svg>` drawing:
 * no scripts, event handlers, embedded documents, animation, styles, entities or references outside itself (only
 * `#id` links and `url(#id)`). A text check always runs (with or without a namespace prefix on elements); when ext-dom
 * is available the file is also parsed and every element and attribute must be on an allowlist. Served files also
 * carry a sandbox CSP (ThemeFileHandler, SecurityHeaders::FILE_SANDBOX).
 */
final class ThemeSvg
{
    private const SVG = 'http://www.w3.org/2000/svg';

    private const XLINK = 'http://www.w3.org/1999/xlink';

    private const FORBIDDEN = [
        '~<!(?:DOCTYPE|ENTITY)~i',
        '~<\s*(?:[\w.-]+:)?(?:script|foreignObject|iframe|embed|object|audio|video|animate\w*|set|style|image|a|'
            . 'html|body)\b~i',
        '~\son[a-z]+\s*=~i',
        '~(?:xlink:)?href\s*=\s*["\']?+\s*+(?!#)~i',
        '~url\s*\(\s*["\']?+\s*+(?!#)~i',
        '~xmlns:(?!xlink\s*=)[\w.-]+\s*=~i',
        '~xmlns\s*=\s*["\'](?!http://www\.w3\.org/2000/svg["\'])~i',
        '~javascript:|@import|expression\s*\(~i',
    ];

    /** Drawing elements a theme SVG may use (local names in the SVG namespace). */
    private const ELEMENTS = ['svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'path', 'rect', 'circle',
        'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'linearGradient', 'radialGradient', 'stop',
        'pattern', 'clipPath', 'mask', 'filter', 'feGaussianBlur', 'feOffset', 'feBlend', 'feColorMatrix',
        'feFlood', 'feComposite', 'feMerge', 'feMergeNode'];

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
        if (class_exists(DOMDocument::class)) {
            self::parsed($svg);
        }
    }

    /** Allowlist check on the parsed document: no network, no entity expansion, SVG namespace only. */
    private static function parsed(string $svg): void
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $document->loadXML($svg, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || !$document->documentElement instanceof DOMElement || $document->doctype !== null) {
            throw new TemplateException('theme_svg_invalid');
        }
        foreach ($document->getElementsByTagName('*') as $element) {
            if (
                !in_array($element->localName, self::ELEMENTS, true)
                || !in_array($element->namespaceURI, [self::SVG, null], true)
            ) {
                throw new TemplateException('theme_svg_invalid');
            }
            foreach ($element->attributes as $attribute) {
                $name = strtolower((string) $attribute->localName);
                $value = trim((string) $attribute->value);
                if (
                    !in_array($attribute->namespaceURI, [null, self::XLINK], true) || str_starts_with($name, 'on')
                    || ($name === 'href' && !str_starts_with($value, '#'))
                    || preg_match('~url\s*\(\s*["\']?+\s*+(?!#)|javascript:|expression\s*\(~i', $value) === 1
                ) {
                    throw new TemplateException('theme_svg_invalid');
                }
            }
        }
    }
}
