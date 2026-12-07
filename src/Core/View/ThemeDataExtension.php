<?php

declare(strict_types=1);

namespace Nolviko\Core\View;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Nolviko\Modules\Users\Domain\RegistrationRejected;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Theme API 1.1 (2026-12-06): read-only data any theme may show. The sources are permission-scoped closures from the
 * composition root; each runs at most once per request and only when a template calls the helper, so pages whose
 * theme does not use them cost nothing. Results are small arrays of strings and numbers, never entities.
 */
final class ThemeDataExtension extends AbstractExtension
{
    private const MAX_EVENTS = 5;

    private const MAX_ONLINE = 20;

    /** Theme API 1.2: longest `popular_threads` / `unanswered_threads` list. */
    private const MAX_THREADS = 10;

    /** @var array<string, mixed> */
    private array $memo = [];

    /**
     * @param Closure(int): list<array{title: string, url: string, starts_on: string, ends_on: string}> $events
     * @param Closure(int): list<array{username: string, url: string}> $online
     * @param Closure(): array{threads: int, posts: int, members: int} $stats
     * @param (Closure(): DateTimeImmutable)|null $today
     * @param (Closure(int, bool): list<array<string, mixed>>)|null $popular Theme API 1.2: most read threads.
     * @param (Closure(int): list<array<string, mixed>>)|null $unanswered Theme API 1.2: unanswered questions.
     * @param (Closure(string): bool)|null $features Theme API 1.3: whether the published theme switched a feature on.
     * @param (Closure(): ?string)|null $requestUrl Theme API 1.3: "Suggest a community" for this viewer, or null.
     */
    public function __construct(
        private readonly Closure $events,
        private readonly Closure $online,
        private readonly Closure $stats,
        private readonly ?Closure $today = null,
        private readonly ?Closure $popular = null,
        private readonly ?Closure $unanswered = null,
        private readonly ?Closure $features = null,
        private readonly ?Closure $requestUrl = null,
    ) {
    }

    /** Helpers without data: theme builds, mail and background tasks compile and render templates that use them. */
    public static function empty(): self
    {
        return new self(
            static fn(int $limit): array => [],
            static fn(int $limit): array => [],
            static fn(): array => ['threads' => 0, 'posts' => 0, 'members' => 0],
        );
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('upcoming_events', $this->upcomingEvents(...)),
            new TwigFunction('online_members', $this->onlineMembers(...)),
            new TwigFunction('forum_stats', fn(): array => $this->memo['stats'] ??= ($this->stats)()),
            new TwigFunction('popular_threads', $this->popularThreads(...)),
            new TwigFunction('unanswered_threads', $this->unansweredThreads(...)),
            new TwigFunction('theme_feature', fn(string $name): bool => $this->features !== null
                && ($this->memo['feature.' . $name] ??= ($this->features)($name))),
            new TwigFunction('community_request_url', fn(): ?string => $this->requestUrl === null ? null
                : ($this->memo['request_url'] ??= [($this->requestUrl)()])[0]),
        ];
    }

    /**
     * @return list<array{title: string, url: string, starts_on: string, ends_on: string, starts: DateTimeImmutable,
     *     days_until: int}>
     */
    public function upcomingEvents(int $limit = 3): array
    {
        if (!isset($this->memo['events'])) {
            $today = ($this->today === null ? new DateTimeImmutable('today', new DateTimeZone('UTC'))
                : ($this->today)())->setTime(0, 0);
            $this->memo['events'] = array_map(static function (array $event) use ($today): array {
                $start = new DateTimeImmutable($event['starts_on'], new DateTimeZone('UTC'));

                return $event + ['starts' => $start, 'days_until' => $start <= $today ? 0
                    : (int) $today->diff($start)->days];
            }, ($this->events)(self::MAX_EVENTS));
        }

        return array_slice($this->memo['events'], 0, max(1, min($limit, self::MAX_EVENTS)));
    }

    /**
     * Most read threads the reader may see; with `solved` only solved questions (theme API 1.2).
     *
     * @return list<array{title: string, url: string, forum: string, forum_url: ?string, replies: int, views: int,
     *     solved: bool, last_activity: ?DateTimeImmutable}>
     */
    public function popularThreads(int $limit = 5, bool $solved = false): array
    {
        $key = 'popular.' . ($solved ? 'solved' : 'all');
        $this->memo[$key] ??= self::threads($this->popular === null ? []
            : ($this->popular)(self::MAX_THREADS, $solved));

        return array_slice($this->memo[$key], 0, max(1, min($limit, self::MAX_THREADS)));
    }

    /**
     * Questions without a reply, newest first (theme API 1.2).
     *
     * @return list<array{title: string, url: string, forum: string, forum_url: ?string, replies: int, views: int,
     *     solved: bool, last_activity: ?DateTimeImmutable}>
     */
    public function unansweredThreads(int $limit = 5): array
    {
        $this->memo['unanswered'] ??= self::threads($this->unanswered === null ? []
            : ($this->unanswered)(self::MAX_THREADS));

        return array_slice($this->memo['unanswered'], 0, max(1, min($limit, self::MAX_THREADS)));
    }

    /**
     * `total` counts at most 20 members; `more` is true when even more are online.
     *
     * @return array{total: int, more: bool, members: list<array{username: string, url: string}>}
     */
    public function onlineMembers(int $limit = 12): array
    {
        $members = $this->memo['online'] ??= ($this->online)(self::MAX_ONLINE + 1);

        return ['total' => min(count($members), self::MAX_ONLINE), 'more' => count($members) > self::MAX_ONLINE,
            'members' => array_slice($members, 0, max(1, min($limit, self::MAX_ONLINE)))];
    }

    /**
     * The online list with the same access rule as the /online page: a guest sees it only when the site shows it to
     * guests (`members.guest_online`), a member only with the directory permission; a refusal reads as empty.
     *
     * @param Closure(bool $guestAllowed): list<array{username: string, url: string}> $directory
     * @return list<array{username: string, url: string}>
     */
    public static function onlineFor(?int $userId, bool $guestsOnline, Closure $directory): array
    {
        if ($userId === null && !$guestsOnline) {
            return [];
        }
        try {
            return $directory($userId === null);
        } catch (RegistrationRejected) {
            return [];
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function threads(array $rows): array
    {
        return array_map(static function (array $row): array {
            $at = $row['last_post_at'] ?? null;
            unset($row['last_post_at']);

            return $row + ['last_activity' => is_string($at) ? new DateTimeImmutable($at, new DateTimeZone('UTC'))
                : null];
        }, $rows);
    }
}
