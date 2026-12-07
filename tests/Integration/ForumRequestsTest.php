<?php

declare(strict_types=1);

namespace Nolviko\Tests\Integration;

use Doctrine\DBAL\Connection;
use Nolviko\Core\Cache\CacheFactory;
use Nolviko\Core\Config\Config;
use Nolviko\Core\Config\Secret;
use Nolviko\Core\Database\ConnectionFactory;
use Nolviko\Core\Settings\SiteSettings;
use Nolviko\Modules\Admin\Infrastructure\ForumAdmin;
use Nolviko\Modules\Community\Infrastructure\CommunityExport;
use Nolviko\Modules\Forums\Domain\ForumRequestRejected;
use Nolviko\Modules\Forums\Infrastructure\DbalForumRepository;
use Nolviko\Modules\Forums\Infrastructure\DbalForumTree;
use Nolviko\Modules\Forums\Infrastructure\ForumRequests;
use Nolviko\Modules\Permissions\Domain\PermissionCatalog;
use Nolviko\Modules\Permissions\Domain\PermissionResolver;
use Nolviko\Modules\Permissions\Domain\SubjectPermissions;
use Nolviko\Modules\Permissions\Infrastructure\DbalPermissionRuleStore;
use Nolviko\Tests\Support\TemporaryDirectory;
use Nolviko\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/** Community requests (2026-12-07, ADR-047): submitting, limits, approval and rejection. */
final class ForumRequestsTest extends TestCase
{
    private Connection $db;

    private TemporaryDirectory $files;

    private SiteSettings $settings;

    private ForumRequests $requests;

    private PermissionResolver $resolver;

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
        $now = gmdate('Y-m-d H:i:s');

        foreach ([1 => 'Admin', 2 => 'Mira', 3 => 'Tomas'] as $id => $name) {
            $this->db->insert('users', ['id' => $id, 'username' => $name, 'username_normalized' => strtolower($name),
                'email' => $name . '@example.test', 'email_normalized' => strtolower($name) . '@example.test',
                'password_hash' => 'unused', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        }

        $this->db->insert('forums', ['id' => 10, 'type' => 'category', 'title' => 'Communities',
            'slug' => 'communities', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('forums', ['id' => 11, 'type' => 'forum', 'title' => 'General', 'slug' => 'general',
            'parent_id' => 10, 'created_at' => $now, 'updated_at' => $now]);
        $this->files = new TemporaryDirectory();
        $db = $this->db;
        $this->settings = new SiteSettings(
            static fn(): Connection => $db,
            (new CacheFactory($this->files->path))->namespace('settings'),
        );
        $this->settings->save(['communities.category' => '10'], [], 1);
        $catalog = PermissionCatalog::core(true);
        $this->resolver = new PermissionResolver(
            $catalog,
            new DbalPermissionRuleStore($this->db, $catalog),
            new DbalForumTree($this->db),
        );
        $this->requests = new ForumRequests(
            $this->db,
            new ForumAdmin(new DbalForumRepository($this->db), $this->db),
            $this->settings,
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->files)) {
            $this->files->remove();
        }
    }

    public function testSubmitStoresPending(): void
    {
        $id = $this->requests->submit($this->member(2), '  Home   Cooking ', 'Recipes', 'No place for it yet');

        self::assertSame([['id' => $id, 'title' => 'Home Cooking', 'status' => 'pending', 'forum_url' => null,
            'forum_id' => null, 'note' => '']], array_map(
                static fn(array $row): array => array_diff_key($row, ['created_at' => 1]),
                $this->requests->mine(2),
            ));
        self::assertSame(1, $this->requests->pendingCount());
    }

    public function testOnePendingPerMember(): void
    {
        $this->requests->submit($this->member(2), 'Home Cooking', '', '');

        $this->assertRefused(
            'request_pending_exists',
            fn() => $this->requests->submit($this->member(2), 'Bikes', '', ''),
        );
    }

    public function testMonthlyLimit(): void
    {
        $this->settings->save(['communities.monthly_limit' => '1'], [], 1);
        $first = $this->requests->submit($this->member(2), 'Home Cooking', '', '');
        $this->requests->reject(1, $first, 'Too close to General');

        $this->assertRefused('request_limit', fn() => $this->requests->submit($this->member(2), 'Bikes', '', ''));
    }

    public function testDuplicatePendingNameRefused(): void
    {
        $this->requests->submit($this->member(2), 'Home Cooking', '', '');

        $this->assertRefused(
            'request_name_taken',
            fn() => $this->requests->submit($this->member(3), 'home  COOKING', '', ''),
        );
    }

    public function testExistingForumNameRefused(): void
    {
        $this->assertRefused(
            'request_name_taken',
            fn() => $this->requests->submit($this->member(2), 'general', '', ''),
        );
    }

    public function testInputLimits(): void
    {
        $this->assertRefused('request_title_invalid', fn() => $this->requests->submit($this->member(2), '  ', '', ''));
        $this->assertRefused(
            'request_too_long',
            fn() => $this->requests->submit($this->member(2), 'Bikes', str_repeat('a', 501), ''),
        );
        $this->assertRefused(
            'request_too_long',
            fn() => $this->requests->submit($this->member(2), 'Bikes', '', str_repeat('a', 1001)),
        );
    }

    public function testRevokedPermissionRefused(): void
    {
        $this->db->insert('user_permission_overrides', ['user_id' => 2, 'permission_key' => 'forum.request',
            'value' => '0']);

        $this->assertRefused('request_not_allowed', fn() => $this->requests->submit($this->member(2), 'Bikes', '', ''));
    }

    public function testApproveCreatesOrdinaryForumUnderCategory(): void
    {
        $id = $this->requests->submit($this->member(2), 'Home Cooking', 'Recipes', 'Why');

        $forum = $this->requests->approve(1, $id, 'Home cooking', 'Recipes and kitchen tips');
        $row = $this->db->fetchAssociative('SELECT type, title, slug, parent_id, description, is_questions '
            . 'FROM forums WHERE id = ?', [$forum]);

        self::assertSame(['forum', 'Home cooking', 'home-cooking', 10, 'Recipes and kitchen tips', 0], [
            $row['type'], $row['title'], $row['slug'], (int) $row['parent_id'], $row['description'],
            (int) $row['is_questions']]);
        self::assertSame('approved', $this->requests->mine(2)[0]['status']);
        self::assertSame($forum, $this->requests->mine(2)[0]['forum_id']);
        self::assertSame(0, $this->requests->pendingCount());
    }

    public function testApproveTwiceCreatesOneForum(): void
    {
        $id = $this->requests->submit($this->member(2), 'Home Cooking', '', '');
        $this->requests->approve(1, $id, 'Home Cooking', '');

        $this->assertRefused('request_not_pending', fn() => $this->requests->approve(1, $id, 'Home Cooking', ''));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM forums WHERE title = 'Home Cooking'"));
    }

    public function testApproveWithoutValidCategoryFails(): void
    {
        $id = $this->requests->submit($this->member(2), 'Home Cooking', '', '');
        $this->settings->save(['communities.category' => '11'], [], 1);

        $this->assertRefused('request_category_missing', fn() => $this->requests->approve(1, $id, 'Home Cooking', ''));
        self::assertSame(1, $this->requests->pendingCount());
    }

    public function testRejectStoresNoteAndNotifies(): void
    {
        $id = $this->requests->submit($this->member(2), 'Home Cooking', '', '');

        $this->requests->reject(1, $id, 'Use General for now');

        self::assertSame(['rejected', 'Use General for now'], [$this->requests->mine(2)[0]['status'],
            $this->requests->mine(2)[0]['note']]);
        self::assertSame('community_no', $this->db->fetchOne(
            'SELECT kind FROM member_notifications WHERE user_id = 2',
        ));
    }

    public function testDecisionsAreAudited(): void
    {
        $approved = $this->requests->submit($this->member(2), 'Home Cooking', '', '');
        $this->requests->approve(1, $approved, 'Home Cooking', '');
        $rejected = $this->requests->submit($this->member(3), 'Bikes', '', '');
        $this->requests->reject(1, $rejected, 'No');

        self::assertSame(['forum_request.approve', 'forum_request.reject'], array_values(array_map(
            'strval',
            $this->db->fetchFirstColumn("SELECT action FROM audit_logs WHERE target_type = 'forum_request' "
                . 'ORDER BY id'),
        )));
        self::assertSame(
            'community_ok',
            $this->db->fetchOne('SELECT kind FROM member_notifications WHERE user_id = 2'),
        );
    }

    /** Review fix: a name whose address is already used gets a free address instead of an error page. */
    public function testApproveWithSlugCollisionUsesFreeAddress(): void
    {
        $this->db->insert('forums', ['id' => 12, 'type' => 'forum', 'title' => 'C', 'slug' => 'c',
            'parent_id' => 10, 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $id = $this->requests->submit($this->member(2), 'C#', '', '');

        $forum = $this->requests->approve(1, $id, 'C#', '');

        self::assertSame('c-' . $id, $this->db->fetchOne('SELECT slug FROM forums WHERE id = ?', [$forum]));
    }

    /** Review fix: a forum with the same name created after the request was sent blocks the approval cleanly. */
    public function testApproveRefusesNameTakenSinceRequest(): void
    {
        $id = $this->requests->submit($this->member(2), 'Bikes', '', '');
        $this->db->insert('forums', ['id' => 12, 'type' => 'forum', 'title' => 'bikes', 'slug' => 'bikes-old',
            'parent_id' => 10, 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);

        $this->assertRefused('request_name_taken', fn() => $this->requests->approve(1, $id, 'Bikes', ''));
        self::assertSame(1, $this->requests->pendingCount());
    }

    /** Review fix: subscribers see forum_request.approved and forum_request.rejected. */
    public function testDecisionEventNames(): void
    {
        $approved = $this->requests->submit($this->member(2), 'Home Cooking', '', '');
        $this->requests->approve(1, $approved, 'Home Cooking', '');
        $rejected = $this->requests->submit($this->member(3), 'Bikes', '', '');
        $this->requests->reject(1, $rejected, 'No');

        self::assertSame(['forum_request.approved', 'forum_request.rejected'], array_values(array_map(
            'strval',
            $this->db->fetchFirstColumn("SELECT event_type FROM outbox_events WHERE event_type LIKE 'forum_request.%' "
                . 'ORDER BY id'),
        )));
    }

    public function testQueueShowsSimilarForum(): void
    {
        $this->requests->submit($this->member(2), 'General chat', 'Talk', 'Because');

        $queue = $this->requests->queue();

        self::assertSame(['Mira', 'General chat', 'Talk', 'Because'], [$queue[0]['username'], $queue[0]['title'],
            $queue[0]['description'], $queue[0]['reason']]);
        self::assertSame('General', $queue[0]['similar']);
    }

    public function testExportAndDeletion(): void
    {
        $this->requests->submit($this->member(2), 'Home Cooking', '', '');

        self::assertStringContainsString('Home Cooking', json_encode(
            (new CommunityExport($this->db, $this->files->path))->snapshot(2),
            JSON_THROW_ON_ERROR,
        ));
        $this->db->delete('users', ['id' => 2]);
        self::assertSame(0, $this->requests->pendingCount());
    }

    private function member(int $id): SubjectPermissions
    {
        return $this->resolver->user($id, [2]);
    }

    private function assertRefused(string $code, callable $action): void
    {
        try {
            $action();
        } catch (ForumRequestRejected $refused) {
            self::assertSame($code, $refused->getMessage());

            return;
        }

        self::fail('expected ' . $code);
    }
}
