<?php

declare(strict_types=1);

namespace Nolviko\Modules\Forums\Infrastructure;

use Closure;
use Doctrine\DBAL\Connection;
use Nolviko\Core\Cache\Cache;
use Nolviko\Core\Routing\CoreRoutes;
use Throwable;

/**
 * Forum ID => slug for forum addresses (ADR-043, 2026-12-02). A small cached map, so building a link never queries
 * per forum. A slug that changed meanwhile only costs one 301: the forum page itself knows the current one.
 */
final readonly class ForumSlugs
{
    private const CACHE_KEY = 'forum-slugs-v1';

    private const TTL = 300;

    /** @param Closure(): Connection $connection */
    public function __construct(private Closure $connection, private Cache $cache)
    {
    }

    /** @return array<int, string> Empty when the database cannot be read. */
    public function all(): array
    {
        $cached = $this->cache->get(self::CACHE_KEY);

        if (is_array($cached)) {
            return array_filter($cached, 'is_string');
        }

        try {
            $rows = ($this->connection)()->fetchAllKeyValue('SELECT id, slug FROM forums');
        } catch (Throwable) {
            return [];
        }

        $slugs = [];

        foreach ($rows as $id => $slug) {
            if (self::valid((string) $slug)) {
                $slugs[(int) $id] = (string) $slug;
            }
        }

        $this->cache->set(self::CACHE_KEY, $slugs, self::TTL);

        return $slugs;
    }

    public static function valid(string $slug): bool
    {
        return preg_match('/^(?:' . CoreRoutes::THREAD_SLUG . ')$/D', $slug) === 1;
    }
}
