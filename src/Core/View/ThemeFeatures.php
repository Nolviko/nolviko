<?php

declare(strict_types=1);

namespace Nolviko\Core\View;

/**
 * Theme API 1.3 (2026-12-07, ADR-047): dormant core features a theme switches on by listing them in theme.json.
 * Only the site's published build counts: a preview or a member's own theme never switches a feature on or off.
 */
final class ThemeFeatures
{
    /** Features a theme may ask for. */
    public const KNOWN = ['community_requests'];

    /** @var list<string>|null */
    private ?array $active = null;

    public function __construct(private readonly ThemeBuildStore $builds)
    {
    }

    /**
     * @return list<string>
     * @throws TemplateException `theme_manifest_invalid:<id>` for a malformed list, `theme_feature_unknown`.
     */
    public static function parse(mixed $value, string $theme): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > count(self::KNOWN)) {
            throw new TemplateException('theme_manifest_invalid:' . $theme);
        }
        foreach ($value as $name) {
            if (!is_string($name)) {
                throw new TemplateException('theme_manifest_invalid:' . $theme);
            }
            if (!in_array($name, self::KNOWN, true)) {
                throw new TemplateException('theme_feature_unknown');
            }
        }
        if (count(array_unique($value)) !== count($value)) {
            throw new TemplateException('theme_manifest_invalid:' . $theme);
        }

        return $value;
    }

    public function has(string $name): bool
    {
        if ($this->active === null) {
            $features = $this->builds->active()['features'] ?? [];
            $this->active = is_array($features) ? array_values(array_filter($features, 'is_string')) : [];
        }

        return in_array($name, $this->active, true);
    }
}
