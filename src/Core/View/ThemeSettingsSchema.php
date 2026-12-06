<?php

declare(strict_types=1);

namespace Nolviko\Core\View;

/**
 * Theme API 1.1 (2026-12-06): the options a theme declares in `theme.json` under `settings`. Values are data only:
 * booleans, one of the declared choices, short plain text or a `#rrggbb` colour. Labels are the theme's own
 * translation keys. A stored value that no longer fits its declaration (a removed choice after an update) reads as
 * the default.
 */
final class ThemeSettingsSchema
{
    public const TYPES = ['boolean', 'choice', 'short_text', 'color'];

    private const MAX = 16;

    /**
     * @param array<mixed> $declared
     * @return array<string, array{type: string, default: bool|string, label: string, options?: list<string>}>
     */
    public static function parse(array $declared, string $themeId): array
    {
        if (count($declared) > self::MAX || ($declared !== [] && array_is_list($declared))) {
            throw new TemplateException('theme_settings_invalid');
        }
        $schema = [];
        foreach ($declared as $name => $entry) {
            $options = is_array($entry) ? ($entry['options'] ?? []) : null;
            if (
                !is_string($name) || preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $name) !== 1 || !is_array($entry)
                || array_diff(array_keys($entry), ['type', 'default', 'label', 'options']) !== []
                || !in_array($entry['type'] ?? null, self::TYPES, true)
                || !is_string($entry['label'] ?? null) || !str_starts_with($entry['label'], 'theme.' . $themeId . '.')
                || strlen($entry['label']) > 120 || !is_array($options) || !array_is_list($options)
                || ($entry['type'] === 'choice') !== ($options !== []) || count($options) > 12
            ) {
                throw new TemplateException('theme_settings_invalid');
            }
            foreach ($options as $option) {
                if (!is_string($option) || preg_match('/^[a-z0-9_-]{1,32}$/D', $option) !== 1) {
                    throw new TemplateException('theme_settings_invalid');
                }
            }
            $item = ['type' => $entry['type'], 'default' => $entry['default'] ?? null, 'label' => $entry['label']];
            if ($options !== []) {
                $item['options'] = $options;
            }
            if (!self::fits($item, $item['default'])) {
                throw new TemplateException('theme_settings_invalid');
            }
            $schema[$name] = $item;
        }

        return $schema;
    }

    /**
     * Effective values: the stored JSON where each value still fits its declaration, else the default.
     *
     * @param array<string, array{type: string, default: bool|string, label: string, options?: list<string>}> $schema
     * @return array<string, bool|string>
     */
    public static function values(array $schema, ?string $stored): array
    {
        $saved = $stored === null || strlen($stored) > 8192 ? null : json_decode($stored, true, 4);
        $saved = is_array($saved) ? $saved : [];
        $values = [];
        foreach ($schema as $name => $item) {
            $values[$name] = array_key_exists($name, $saved) && self::fits($item, $saved[$name])
                ? $saved[$name] : $item['default'];
        }

        return $values;
    }

    /**
     * Values from the admin form: an unticked checkbox is false, text is trimmed, colours are lower-cased.
     *
     * @param array<string, array{type: string, default: bool|string, label: string, options?: list<string>}> $schema
     * @param array<string, mixed> $input
     * @return array<string, bool|string>
     */
    public static function clean(array $schema, array $input): array
    {
        $values = [];
        foreach ($schema as $name => $item) {
            $raw = $input[$name] ?? null;
            $value = match ($item['type']) {
                'boolean' => $raw === '1' || $raw === true,
                'color' => is_string($raw) ? strtolower(trim($raw)) : $item['default'],
                default => is_string($raw) ? trim($raw) : $item['default'],
            };
            if (!self::fits($item, $value)) {
                throw new TemplateException('theme_settings_invalid');
            }
            $values[$name] = $value;
        }

        return $values;
    }

    /** @param array{type: string, default: mixed, label: string, options?: list<string>} $item */
    private static function fits(array $item, mixed $value): bool
    {
        return match ($item['type']) {
            'boolean' => is_bool($value),
            'choice' => is_string($value) && in_array($value, $item['options'] ?? [], true),
            'short_text' => is_string($value) && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= 80
                && preg_match('/[\x00-\x1f\x7f]/', $value) !== 1,
            'color' => is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/D', $value) === 1,
            default => false,
        };
    }
}
