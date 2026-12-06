<?php

declare(strict_types=1);

namespace Nolviko\Modules\Forums\Infrastructure;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Nolviko\Modules\Permissions\Domain\ForumScope;

/** Thread and post totals of the forums a viewer may read (theme API 1.1 `forum_stats()`), from forum_statistics. */
final readonly class ForumTotals
{
    public function __construct(private Connection $db)
    {
    }

    /** @return array{threads: int, posts: int} */
    public function of(ForumScope $scope): array
    {
        if ($scope->forumIds === []) {
            return ['threads' => 0, 'posts' => 0];
        }
        $row = $this->db->fetchAssociative(
            'SELECT COALESCE(SUM(thread_count), 0) AS threads, COALESCE(SUM(post_count), 0) AS posts '
                . 'FROM forum_statistics WHERE forum_id IN (?)',
            [$scope->forumIds],
            [ArrayParameterType::INTEGER],
        );

        return ['threads' => (int) ($row['threads'] ?? 0), 'posts' => (int) ($row['posts'] ?? 0)];
    }
}
