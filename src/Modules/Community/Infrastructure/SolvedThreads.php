<?php

declare(strict_types=1);

namespace Nolviko\Modules\Community\Infrastructure;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

/** One bounded query per call; see SolvedThreadsReader for the rule. */
final class SolvedThreads implements SolvedThreadsReader
{
    private const MAX_THREADS = 100;

    /** The accepted answer, joined only while its post is visible in the same thread. */
    private const SOLUTION_JOIN = 'LEFT JOIN thread_solutions s ON s.thread_id = t.id '
        . 'LEFT JOIN posts p ON p.id = s.post_id AND p.thread_id = t.id '
        . "AND p.status = 'visible' AND p.deleted_at IS NULL ";

    public function __construct(private readonly Connection $db)
    {
    }

    public function states(array $threadIds): array
    {
        if ($threadIds === []) {
            return [];
        }
        if (count($threadIds) > self::MAX_THREADS) {
            throw new InvalidArgumentException('solved_threads_budget');
        }

        $states = [];
        $rows = $this->db->fetchAllAssociative(
            'SELECT t.id, p.id AS post_id FROM threads t INNER JOIN forums f ON f.id = t.forum_id '
                . self::SOLUTION_JOIN
                . 'WHERE t.id IN (?) AND f.is_questions = 1 AND t.moved_to_thread_id IS NULL',
            [array_values(array_map('intval', $threadIds))],
            [ArrayParameterType::INTEGER],
        );

        foreach ($rows as $row) {
            $states[(int) $row['id']] = $row['post_id'] !== null;
        }

        return $states;
    }

    public function counts(array $forumIds): array
    {
        if ($forumIds === []) {
            return [];
        }

        $counts = [];
        $ids = array_values(array_map('intval', $forumIds));
        // Question forums first (the small forums table), 0 included, so themes can tell one without answers yet;
        // the count is driven by the solutions table, so its cost follows solutions, not threads (review fix).
        foreach (
            $this->db->fetchFirstColumn(
                'SELECT id FROM forums WHERE id IN (?) AND is_questions = 1',
                [$ids],
                [ArrayParameterType::INTEGER],
            ) as $forum
        ) {
            $counts[(int) $forum] = 0;
        }

        if ($counts === []) {
            return [];
        }

        $rows = $this->db->fetchAllAssociative(
            'SELECT t.forum_id, COUNT(*) AS solved FROM thread_solutions s '
                . 'INNER JOIN threads t ON t.id = s.thread_id '
                . 'INNER JOIN posts p ON p.id = s.post_id AND p.thread_id = t.id '
                . "WHERE t.forum_id IN (?) AND t.status = 'visible' AND t.deleted_at IS NULL "
                . "AND t.moved_to_thread_id IS NULL AND p.status = 'visible' AND p.deleted_at IS NULL "
                . 'GROUP BY t.forum_id',
            [array_keys($counts)],
            [ArrayParameterType::INTEGER],
        );

        foreach ($rows as $row) {
            $counts[(int) $row['forum_id']] = (int) $row['solved'];
        }

        return $counts;
    }

    public function accepted(int $threadId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT p.id, u.username FROM threads t INNER JOIN forums f ON f.id = t.forum_id '
                . self::SOLUTION_JOIN
                . 'LEFT JOIN users u ON u.id = p.user_id '
                . 'WHERE t.id = ? AND f.is_questions = 1 AND p.id IS NOT NULL',
            [$threadId],
        );

        return $row === false ? null
            : ['post' => (int) $row['id'], 'author' => $row['username'] === null ? null : (string) $row['username']];
    }
}
