<?php

declare(strict_types=1);

namespace Nolviko\Modules\Community\Infrastructure;

/**
 * Theme API 1.2 (2026-12-07): solved state of threads in question forums. A solution counts only while its post is
 * visible in the same thread and the forum is a question forum (the rule of CommunityRead::threadTools).
 */
interface SolvedThreadsReader
{
    /**
     * @param list<int> $threadIds At most 100 (one list page).
     * @return array<int, bool> Thread id => solved; only threads in a question forum (moved stubs left out).
     */
    public function states(array $threadIds): array;

    /**
     * @param list<int> $forumIds Forums the caller already shows (permission-filtered).
     * @return array<int, int> Forum id => solved visible threads, 0 included; question forums only.
     */
    public function counts(array $forumIds): array;

    /**
     * The accepted answer under the same rule, or null.
     *
     * @return array{post: int, author: ?string}|null
     */
    public function accepted(int $threadId): ?array;
}
