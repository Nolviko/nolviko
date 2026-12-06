<?php

declare(strict_types=1);

namespace Nolviko\Tests\Support;

use Nolviko\Modules\Community\Infrastructure\SolvedThreadsReader;

/** Answers from fixed maps and counts calls, so tests can prove a page did not ask (theme API 1.2). */
final class FakeSolvedThreads implements SolvedThreadsReader
{
    /** @var array<string, int> */
    public array $calls = ['states' => 0, 'counts' => 0, 'accepted' => 0];

    /**
     * @param array<int, bool> $states
     * @param array<int, int> $counts
     * @param array<int, array{post: int, author: ?string}> $accepted
     */
    public function __construct(
        private readonly array $states = [],
        private readonly array $counts = [],
        private readonly array $accepted = [],
    ) {
    }

    public function states(array $threadIds): array
    {
        $this->calls['states']++;

        return array_intersect_key($this->states, array_flip($threadIds));
    }

    public function counts(array $forumIds): array
    {
        $this->calls['counts']++;

        return array_intersect_key($this->counts, array_flip($forumIds));
    }

    public function accepted(int $threadId): ?array
    {
        $this->calls['accepted']++;

        return $this->accepted[$threadId] ?? null;
    }
}
