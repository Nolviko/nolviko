<?php

declare(strict_types=1);

namespace Nolviko\Core\View;

use Closure;
use Doctrine\DBAL\Connection;
use Nolviko\Core\Cache\Cache;
use Throwable;

/**
 * Stored values of theme settings (theme API 1.1): one `settings` row per theme, key `theme.<id>`, a JSON object
 * checked against the theme's declaration on every read (ThemeSettingsSchema::values). Admin settings storage as in
 * ADR-034; the database is asked only for a theme that declares settings.
 */
final class ThemeSettings
{
    private const TTL = 300;

    /** @param Closure(): Connection $connection */
    public function __construct(private readonly Closure $connection, private readonly Cache $cache)
    {
    }

    public function stored(string $themeId): ?string
    {
        $key = 'theme.' . $themeId;
        $cached = $this->cache->get('theme-settings.' . $themeId);
        if (is_array($cached)) {
            return is_string($cached['value'] ?? null) ? $cached['value'] : null;
        }
        try {
            $value = ($this->connection)()->fetchOne(
                'SELECT setting_value FROM settings WHERE setting_key = ?',
                [$key],
            );
        } catch (Throwable) {
            return null;
        }
        $value = is_string($value) ? $value : null;
        $this->cache->set('theme-settings.' . $themeId, ['value' => $value], self::TTL);

        return $value;
    }

    /** @param array<string, bool|string> $values Already cleaned by ThemeSettingsSchema::clean(). */
    public function save(string $themeId, array $values, int $actorId): void
    {
        $key = 'theme.' . $themeId;
        $json = json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        ($this->connection)()->transactional(static function (Connection $db) use ($key, $json, $actorId): void {
            $now = gmdate('Y-m-d H:i:s');
            $db->delete('settings', ['setting_key' => $key]);
            $db->insert('settings', ['setting_key' => $key, 'setting_value' => $json, 'value_type' => 'string',
                'updated_at' => $now]);
            $db->insert('audit_logs', ['actor_id' => $actorId, 'action' => 'admin.theme_settings_changed',
                'target_type' => 'settings', 'target_id' => 0, 'reason' => null,
                'details' => json_encode(['key' => $key], JSON_THROW_ON_ERROR), 'created_at' => $now]);
        });
        $this->cache->set('theme-settings.' . $themeId, ['value' => $json], self::TTL);
    }
}
