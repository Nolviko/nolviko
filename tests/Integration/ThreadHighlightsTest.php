<?php

declare(strict_types=1);

namespace Nolviko\Tests\Integration;

use Doctrine\DBAL\Connection;
use Nolviko\Core\Cache\FileCache;
use Nolviko\Core\Config\Config;
use Nolviko\Core\Config\Secret;
use Nolviko\Core\Database\ConnectionFactory;
use Nolviko\Modules\Community\Infrastructure\CommunityInteractions;
use Nolviko\Modules\Permissions\Domain\ForumScope;
use Nolviko\Modules\Threads\Infrastructure\ThreadHighlights;
use Nolviko\Tests\Support\TemporaryDirectory;
use Nolviko\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/** Theme API 1.2 (2026-12-07): cross-forum thread lists for themes, limited to the reader's forums. */
final class ThreadHighlightsTest extends TestCase
{
    private Connection $db;

    private ThreadHighlights $highlights;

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
        $now = CommunityInteractions::now();
        $this->db->insert('users', ['id' => 1, 'username' => 'Alice', 'username_normalized' => 'alice',
            'email' => 'a@example.test', 'email_normalized' => 'a@example.test', 'password_hash' => 'unused',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);

        // Forum 1: questions (readable); 2: questions (not readable); 3: ordinary (readable).
        foreach ([1 => 1, 2 => 1, 3 => 0] as $forum => $questions) {
            $this->db->insert('forums', ['id' => $forum, 'type' => 'forum', 'title' => 'F' . $forum,
                'slug' => 'f' . $forum, 'is_questions' => $questions, 'created_at' => $now, 'updated_at' => $now]);
        }

        // Thread => [forum, views, replies, status, solved (visible solution), created minute]
        $threads = [
            10 => [1, 500, 4, 'visible', true, 1],
            11 => [1, 900, 0, 'visible', false, 2],
            12 => [1, 50, 0, 'visible', false, 3],
            13 => [2, 9999, 0, 'visible', true, 4],
            14 => [3, 700, 2, 'visible', false, 5],
            15 => [1, 8000, 0, 'hidden', true, 6],
            16 => [1, 300, 1, 'visible', false, 7],
        ];

        foreach ($threads as $id => [$forum, $views, $replies, $status, $solved, $minute]) {
            $at = sprintf('2026-12-01 10:%02d:00.000000', $minute);
            $this->db->insert('threads', ['id' => $id, 'forum_id' => $forum, 'user_id' => 1, 'title' => 'T' . $id,
                'slug' => 't' . $id, 'status' => $status, 'view_count' => $views, 'reply_count' => $replies,
                'created_at' => $at, 'updated_at' => $at, 'last_post_at' => $at]);
            $this->db->insert('posts', ['id' => $id * 10, 'thread_id' => $id, 'user_id' => 1, 'content' => 'Post',
                'content_format' => 'bbcode', 'status' => 'visible', 'created_at' => $at, 'updated_at' => $at]);

            if ($solved) {
                $this->db->insert('thread_solutions', ['thread_id' => $id, 'post_id' => $id * 10, 'user_id' => 1,
                    'created_at' => $at]);
            }
        }

        $this->highlights = new ThreadHighlights($this->db);
    }

    public function testPopularOrdersByViewsWithinScope(): void
    {
        $rows = $this->highlights->popular(new ForumScope([1, 3]), 3, false);

        self::assertSame([11, 14, 10], array_column($rows, 'thread_id'));
        self::assertSame(['F1', 900, 0, false], [$rows[0]['forum_title'], $rows[0]['views'], $rows[0]['replies'],
            $rows[0]['solved']]);
        self::assertTrue($rows[2]['solved']);
    }

    public function testPopularSolvedOnlyFromQuestionForums(): void
    {
        self::assertSame([10], array_column($this->highlights->popular(new ForumScope([1, 3]), 5, true), 'thread_id'));
    }

    public function testUnansweredExcludesRepliedAndHidden(): void
    {
        self::assertSame(
            [12, 11],
            array_column($this->highlights->unanswered(new ForumScope([1, 3]), 5), 'thread_id'),
        );
    }

    /** Review fix: the lists are cached briefly per scope, so a busy home page does not sort the board each time. */
    public function testListsAreCachedPerScope(): void
    {
        $files = new TemporaryDirectory();

        try {
            $cached = new ThreadHighlights($this->db, new FileCache($files->path . '/lists', $files->path));
            self::assertSame(11, $cached->popular(new ForumScope([1, 3]), 3, false)[0]['thread_id']);
            $this->db->update('threads', ['view_count' => 5000], ['id' => 12]);

            self::assertSame(11, $cached->popular(new ForumScope([1, 3]), 3, false)[0]['thread_id'], 'cached');
            self::assertSame(12, $cached->popular(new ForumScope([1]), 3, false)[0]['thread_id'], 'other scope');
            self::assertSame(12, $this->highlights->popular(new ForumScope([1, 3]), 3, false)[0]['thread_id']);
        } finally {
            $files->remove();
        }
    }

    public function testHelpersRespectScope(): void
    {
        self::assertSame([], $this->highlights->popular(new ForumScope([]), 5, false));
        self::assertSame([], $this->highlights->unanswered(new ForumScope([3]), 5));
        $solved = $this->highlights->popular(new ForumScope([1]), 10, true);

        self::assertNotContains(13, array_column($solved, 'thread_id'));
    }
}
