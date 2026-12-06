<?php

declare(strict_types=1);

namespace Nolviko\Modules\Threads\Infrastructure;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Nolviko\Core\Cache\Cache;
use Nolviko\Modules\Permissions\Domain\ForumScope;

/**
 * Theme API 1.2 (2026-12-07): short cross-forum thread lists for themes (most read, unanswered questions), limited to
 * the reader's forums and to visible threads. "Solved" follows the accepted-answer rule of CommunityRead: a question
 * forum and a solution post that is visible in the same thread.
 */
final class ThreadHighlights
{
    public const MAX = 10;

    /** Review fix (2026-12-07): lists are kept this long per reader scope, so busy home pages do not re-sort. */
    public const TTL = 300;

    private const COLUMNS = 'SELECT t.id AS thread_id, t.title, t.slug, t.forum_id, f.title AS forum_title, '
        . 't.reply_count, t.view_count, t.last_post_at, '
        . 'CASE WHEN f.is_questions = 1 AND p.id IS NOT NULL THEN 1 ELSE 0 END AS solved ';

    private const VISIBLE = "WHERE t.forum_id IN (?) AND t.status = 'visible' AND t.deleted_at IS NULL "
        . 'AND t.moved_to_thread_id IS NULL ';

    private const SELECT = self::COLUMNS
        . 'FROM threads t INNER JOIN forums f ON f.id = t.forum_id '
        . 'LEFT JOIN thread_solutions s ON s.thread_id = t.id '
        . 'LEFT JOIN posts p ON p.id = s.post_id AND p.thread_id = t.id '
        . "AND p.status = 'visible' AND p.deleted_at IS NULL "
        . self::VISIBLE;

    /** Solved questions only, driven by the (much smaller) solutions table instead of every thread. */
    private const SOLVED = self::COLUMNS
        . 'FROM thread_solutions s INNER JOIN threads t ON t.id = s.thread_id '
        . 'INNER JOIN forums f ON f.id = t.forum_id '
        . 'INNER JOIN posts p ON p.id = s.post_id AND p.thread_id = t.id '
        . "AND p.status = 'visible' AND p.deleted_at IS NULL "
        . self::VISIBLE . 'AND f.is_questions = 1 ';

    public function __construct(private readonly Connection $db, private readonly ?Cache $cache = null)
    {
    }

    /**
     * Most viewed threads; with `$solvedOnly` only solved questions.
     *
     * @return list<array{thread_id: int, title: string, slug: ?string, forum_id: int, forum_title: string,
     *     replies: int, views: int, solved: bool, last_post_at: ?string}>
     */
    public function popular(ForumScope $scope, int $limit, bool $solvedOnly): array
    {
        return $this->rows(
            $scope,
            ($solvedOnly ? self::SOLVED : self::SELECT) . 'ORDER BY t.view_count DESC, t.id DESC',
            $limit,
            'popular.' . ($solvedOnly ? 'solved' : 'all'),
        );
    }

    /**
     * Questions nobody has answered yet, newest first.
     *
     * @return list<array{thread_id: int, title: string, slug: ?string, forum_id: int, forum_title: string,
     *     replies: int, views: int, solved: bool, last_post_at: ?string}>
     */
    public function unanswered(ForumScope $scope, int $limit): array
    {
        return $this->rows($scope, self::SELECT . 'AND f.is_questions = 1 AND t.reply_count = 0 '
            . 'ORDER BY t.created_at DESC, t.id DESC', $limit, 'unanswered');
    }

    /**
     * @return list<array{thread_id: int, title: string, slug: ?string, forum_id: int, forum_title: string,
     *     replies: int, views: int, solved: bool, last_post_at: ?string}>
     */
    private function rows(ForumScope $scope, string $sql, int $limit, string $kind): array
    {
        if ($scope->forumIds === []) {
            return [];
        }

        $limit = max(1, min($limit, self::MAX));
        $ids = array_values($scope->forumIds);
        sort($ids);
        $load = fn(): array => $this->query($sql, $ids, $limit);

        return $this->cache === null ? $load()
            : $this->cache->remember($kind . '.' . $limit . '.' . sha1(implode(',', $ids)), self::TTL, $load);
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function query(string $sql, array $ids, int $limit): array
    {
        return array_map(static fn(array $row): array => [
            'thread_id' => (int) $row['thread_id'],
            'title' => (string) $row['title'],
            'slug' => $row['slug'] === null ? null : (string) $row['slug'],
            'forum_id' => (int) $row['forum_id'],
            'forum_title' => (string) $row['forum_title'],
            'replies' => (int) $row['reply_count'],
            'views' => (int) $row['view_count'],
            'solved' => (int) $row['solved'] === 1,
            'last_post_at' => $row['last_post_at'] === null ? null : (string) $row['last_post_at'],
        ], $this->db->fetchAllAssociative(
            $sql . ' LIMIT ' . $limit,
            [$ids],
            [ArrayParameterType::INTEGER],
        ));
    }
}
