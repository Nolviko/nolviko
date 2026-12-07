<?php

declare(strict_types=1);

namespace Nolviko\Tests\Integration;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Nolviko\Core\Cache\CacheFactory;
use Nolviko\Core\Config\Config;
use Nolviko\Core\Config\Secret;
use Nolviko\Core\Database\ConnectionFactory;
use Nolviko\Core\Settings\SiteSettings;
use Nolviko\Modules\Permissions\Domain\PermissionCatalog;
use Nolviko\Tests\Support\TemporaryDirectory;
use Nolviko\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/** Community requests (2026-12-07, ADR-047): table, permission seed and settings. */
final class ForumRequestsSchemaTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        if ((getenv('FORUM_TEST_DB_HOST') ?: '') === '') {
            self::markTestSkipped('FORUM_TEST_DB_HOST not set');
        }

        $this->db = ConnectionFactory::create(new Config(
            TestDatabase::driver(),
            (string) getenv('FORUM_TEST_DB_HOST'),
            null,
            (string) getenv('FORUM_TEST_DB_NAME'),
            (string) getenv('FORUM_TEST_DB_USER'),
            new Secret((string) getenv('FORUM_TEST_DB_PASSWORD')),
            new Secret(str_repeat('s', 32))
        ));

        if (!TestDatabase::isDisposable($this->db)) {
            self::fail('refusing installed forum');
        }

        TestDatabase::reset($this->db);
    }

    public function testMigrationCreatesTableOnAllEngines(): void
    {
        $columns = array_map(
            static fn(object $column): string => $column->getName(),
            $this->db->createSchemaManager()->listTableColumns('forum_requests'),
        );

        foreach (
            ['id', 'user_id', 'title', 'title_key', 'description', 'reason', 'status', 'forum_id', 'decided_by',
            'decided_at', 'note', 'created_at'] as $name
        ) {
            self::assertContains($name, array_values($columns), $name);
        }
    }

    public function testRequestPermissionAllowedByDefault(): void
    {
        $definition = PermissionCatalog::core()->find('forum.request');

        self::assertNotNull($definition);
        self::assertTrue($definition->defaultValue());
        self::assertFalse((bool) $this->db->fetchOne(
            "SELECT COUNT(*) FROM usergroup_permissions WHERE permission_key = 'forum.request'",
        ), 'no stored rules: the default applies, so updated sites behave like new ones');
    }

    public function testMonthlyLimitBounds(): void
    {
        $files = new TemporaryDirectory();
        $db = $this->db;
        $now = gmdate('Y-m-d H:i:s');
        $db->insert('users', ['id' => 1, 'username' => 'Admin', 'username_normalized' => 'admin',
            'email' => 'a@example.test', 'email_normalized' => 'a@example.test', 'password_hash' => 'unused',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);

        try {
            $settings = new SiteSettings(static fn(): Connection => $db, (new CacheFactory($files->path))
                ->namespace('settings'));
            self::assertNull($settings->get('communities.monthly_limit'));
            self::assertSame('3', SiteSettings::DEFAULTS['communities.monthly_limit']);
            $settings->save(['communities.monthly_limit' => '20', 'communities.category' => '0'], [], 1);
            self::assertSame('20', $settings->get('communities.monthly_limit'));

            $this->expectException(InvalidArgumentException::class);
            $settings->save(['communities.monthly_limit' => '21'], [], 1);
        } finally {
            $files->remove();
        }
    }
}
