<?php

declare(strict_types=1);

namespace Nolviko\Tests\Integration;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Nolviko\Core\Config\Config;
use Nolviko\Core\Config\Secret;
use Nolviko\Core\Database\ConnectionFactory;
use Nolviko\Modules\Community\Infrastructure\CommunityInteractions;
use Nolviko\Modules\Community\Infrastructure\SolvedThreads;
use Nolviko\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/** Theme API 1.2 (2026-12-07): solved state of question threads, with the accepted-answer visibility rule. */
final class SolvedThreadsTest extends TestCase
{
    private Connection $db;

    private SolvedThreads $solved;

    private string $now;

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
        $this->now = CommunityInteractions::now();
        $this->db->insert('users', ['id' => 1, 'username' => 'Alice', 'username_normalized' => 'alice',
            'email' => 'a@example.test', 'email_normalized' => 'a@example.test', 'password_hash' => 'unused',
            'status' => 'active', 'created_at' => $this->now, 'updated_at' => $this->now]);

        // Forums 1, 2 and 4 are question forums (4 has no threads), 3 is an ordinary forum.
        foreach ([1 => 1, 2 => 1, 3 => 0, 4 => 1] as $forum => $questions) {
            $this->db->insert('forums', ['id' => $forum, 'type' => 'forum', 'title' => 'F' . $forum,
                'slug' => 'f' . $forum, 'is_questions' => $questions, 'created_at' => $this->now,
                'updated_at' => $this->now]);
        }

        // Thread => [forum, status, solution post status or null, moved]
        $threads = [
            10 => [1, 'visible', 'visible', false],
            11 => [1, 'visible', null, false],
            12 => [1, 'visible', 'hidden', false],
            13 => [2, 'visible', 'visible', false],
            14 => [3, 'visible', 'visible', false],
            15 => [1, 'hidden', 'visible', false],
            16 => [1, 'visible', 'visible', true],
        ];

        foreach ($threads as $id => [$forum, $status, $solution, $moved]) {
            $this->db->insert('threads', ['id' => $id, 'forum_id' => $forum, 'user_id' => 1, 'title' => 'T' . $id,
                'slug' => 't' . $id, 'status' => $status, 'created_at' => $this->now, 'updated_at' => $this->now]);
            $this->post($id * 10, $id, 'visible');

            if ($solution !== null) {
                $this->post($id * 10 + 1, $id, $solution);
                $this->db->insert('thread_solutions', ['thread_id' => $id, 'post_id' => $id * 10 + 1,
                    'user_id' => 1, 'created_at' => $this->now]);
            }
        }

        $this->db->update('threads', ['moved_to_thread_id' => 10], ['id' => 16]);
        $this->solved = new SolvedThreads($this->db);
    }

    public function testStatesMarksSolvedAndOpenQuestions(): void
    {
        self::assertSame([10 => true, 11 => false], $this->sorted($this->solved->states([10, 11])));
    }

    public function testStatesOmitsNonQuestionThreads(): void
    {
        self::assertSame([13 => true], $this->solved->states([13, 14]));
        self::assertSame([], $this->solved->states([]));
    }

    public function testHiddenSolutionPostIsNotSolved(): void
    {
        self::assertSame([12 => false], $this->solved->states([12]));
        self::assertNull($this->solved->accepted(12));
    }

    public function testSolutionInNonQuestionForumIgnored(): void
    {
        self::assertNull($this->solved->accepted(14));
        self::assertSame([], $this->solved->counts([3]));
    }

    public function testCountsOnlyForGivenForums(): void
    {
        self::assertSame([1 => 1], $this->solved->counts([1]));
        self::assertSame([1 => 1, 2 => 1], $this->sorted($this->solved->counts([1, 2, 3])));
        self::assertSame([], $this->solved->counts([]));
    }

    /** A question forum without solved threads reads 0 (not null), so themes can tell it from ordinary forums. */
    public function testCountsZeroForQuestionForumWithoutSolutions(): void
    {
        self::assertSame([4 => 0], $this->solved->counts([3, 4]));
    }

    public function testCountsSkipHiddenAndMovedThreads(): void
    {
        // Threads 15 (hidden) and 16 (moved) have visible solutions but do not count; a hidden thread's row
        // (moderators see it) still carries its state, a moved stub does not.
        self::assertSame([1 => 1], $this->solved->counts([1]));
        self::assertSame([15 => true], $this->solved->states([15, 16]));
    }

    public function testAcceptedReturnsVisiblePostId(): void
    {
        self::assertSame(['post' => 101, 'author' => 'Alice'], $this->solved->accepted(10));
        self::assertNull($this->solved->accepted(11));
    }

    public function testBudgetOver100Throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('solved_threads_budget');
        $this->solved->states(range(1, 101));
    }

    private function post(int $id, int $thread, string $status): void
    {
        $this->db->insert('posts', ['id' => $id, 'thread_id' => $thread, 'user_id' => 1, 'content' => 'Post',
            'content_format' => 'bbcode', 'status' => $status, 'created_at' => $this->now,
            'updated_at' => $this->now]);
    }

    /**
     * @param array<int, mixed> $values
     * @return array<int, mixed>
     */
    private function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }
}
