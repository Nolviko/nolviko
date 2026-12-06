<?php

declare(strict_types=1);

namespace Nolviko\Tests\Unit\View;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Nolviko\Core\View\ThemeBuildStore;
use Nolviko\Core\View\ThemeDataExtension;
use Nolviko\Modules\Calendar\Infrastructure\CalendarEvents;
use Nolviko\Modules\Forums\Infrastructure\ForumTotals;
use Nolviko\Modules\Permissions\Domain\ForumScope;
use Nolviko\Modules\Users\Domain\RegistrationRejected;
use Nolviko\Tests\Support\TemporaryDirectory;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/** Theme API 1.1 (2026-12-06): read-only helpers for themes, called only when a template uses them. */
final class ThemeDataExtensionTest extends TestCase
{
    /** @var array<string, list<int>> */
    private array $calls = ['events' => [], 'online' => [], 'stats' => [], 'popular' => [], 'unanswered' => []];

    public function testHelperNotCalledWhenTemplateDoesNotUseIt(): void
    {
        self::assertSame('plain', $this->render('plain'));
        self::assertSame(
            ['events' => [], 'online' => [], 'stats' => [], 'popular' => [], 'unanswered' => []],
            $this->calls
        );
    }

    public function testEventsOrderedClampedAndCounted(): void
    {
        $out = $this->render('{% for e in upcoming_events(99) %}{{ e.title }}:{{ e.days_until }};{% endfor %}'
            . '{{ upcoming_events(1)|length }}');

        self::assertSame('Now:0;Soon:2;Later:30;1', $out);
        self::assertSame([5], $this->calls['events']);
        self::assertSame('2026-12-08', $this->render('{{ upcoming_events(3)[1].starts|date("Y-m-d") }}'));
    }

    public function testOnlineClampedAndMemoised(): void
    {
        $out = $this->render('{{ online_members(0).members|length }}/{{ online_members(50).total }}'
            . '{{ online_members().members[0].username }}');

        self::assertSame('1/3Mira', $out);
        self::assertSame([21], $this->calls['online']);
    }

    public function testGuestOnlineOffReturnsEmptyForGuests(): void
    {
        $calls = [];
        $directory = function (bool $guestAllowed) use (&$calls): array {
            $calls[] = $guestAllowed;

            return [['username' => 'Mira', 'url' => '/m']];
        };

        self::assertSame([], ThemeDataExtension::onlineFor(null, false, $directory));
        self::assertSame([], $calls);
        self::assertCount(1, ThemeDataExtension::onlineFor(null, true, $directory));
        self::assertCount(1, ThemeDataExtension::onlineFor(7, false, $directory));
        self::assertCount(1, ThemeDataExtension::onlineFor(7, true, $directory));
        self::assertSame([true, false, false], $calls);
        self::assertSame([], ThemeDataExtension::onlineFor(7, true, static function (): array {
            throw new RegistrationRejected(['community_denied']);
        }));
    }

    public function testOnlineTotalBeyondTheLimitIsMarked(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{% set o = online_members(5) %}{{ o.total }}{{ o.more ? "+" }}'
            . '/{{ o.members|length }}']));
        $twig->addExtension(new ThemeDataExtension(
            static fn(int $limit): array => [],
            static fn(int $limit): array => array_fill(0, min($limit, 25), ['username' => 'x', 'url' => '/x']),
            static fn(): array => ['threads' => 0, 'posts' => 0, 'members' => 0],
        ));

        self::assertSame('20+/5', $twig->render('t'));
    }

    /** Theme API 1.2: lists are fetched once per variant at the maximum size and sliced per call. */
    public function testPopularClampsAndMemoises(): void
    {
        $out = $this->render('{{ popular_threads(99)|length }}/{{ popular_threads(0)|length }}/'
            . '{{ popular_threads(2, true)|length }}/{{ popular_threads()|length }}/'
            . '{{ unanswered_threads(3)|length }}');

        self::assertSame('10/1/2/5/3', $out);
        self::assertSame([[10, false], [10, true]], $this->calls['popular']);
        self::assertSame([10], $this->calls['unanswered']);
    }

    public function testListItemsCarryLastActivity(): void
    {
        $template = '{% set t = popular_threads(1)[0] %}{{ t.title }}|{{ t.forum }}|{{ t.replies }}|{{ t.views }}|'
            . '{{ t.solved ? "y" : "n" }}|{{ t.last_activity|date("Y-m-d") }}|'
            . '{{ unanswered_threads(1)[0].last_activity is null ? "none" : "set" }}';

        self::assertSame('Thread 1|Help|3|100|y|2026-12-05|none', $this->render($template));
    }

    public function testUnansweredEmptyWithoutScope(): void
    {
        $template = '{{ popular_threads()|length }}{{ unanswered_threads()|length }}';
        $twig = new Environment(new ArrayLoader(['t' => $template]), ['strict_variables' => true]);
        $twig->addExtension(ThemeDataExtension::empty());

        self::assertSame('00', $twig->render('t'));
    }

    public function testStats(): void
    {
        $template = '{% set s = forum_stats() %}{{ s.threads }}/{{ s.posts }}/{{ s.members }}';

        self::assertSame('4/9/2', $this->render($template));
    }

    public function testEventsOnlyFromVisibleForums(): void
    {
        $db = $this->database();
        $rows = (new CalendarEvents($db))->upcoming(
            new ForumScope([1]),
            new DateTimeImmutable('2026-12-06', new DateTimeZone('UTC')),
            5,
        );

        self::assertSame(['Final', 'Meetup'], array_column($rows, 'title'));
        self::assertSame([], (new CalendarEvents($db))->upcoming(new ForumScope([]), new DateTimeImmutable(), 5));
    }

    public function testStatsCountOnlyVisibleForums(): void
    {
        $totals = new ForumTotals($this->database());

        self::assertSame(['threads' => 3, 'posts' => 10], $totals->of(new ForumScope([1])));
        self::assertSame(['threads' => 0, 'posts' => 0], $totals->of(new ForumScope([])));
    }

    public function testThemeUsingHelpersBuilds(): void
    {
        $files = new TemporaryDirectory();
        $files->write('app/themes/default/theme.json', '{"id":"default","parent":null}');
        $files->write('app/views/layouts/page.twig', '{% block content %}{% endblock %}');
        $files->writeCatalog('app/translations/en', 'core', ['core.title' => 'Fixture']);
        $files->write('storage/marker', 'fixture');
        $files->write('app/themes/x/theme.json', '{"id":"x","parent":"default"}');
        $files->write('app/themes/x/views/x/box.twig', '{{ upcoming_events(1)|length }}{{ online_members().total }}'
            . '{{ forum_stats().threads }}');
        $builds = new ThemeBuildStore($files->path . '/app', $files->path . '/storage');

        try {
            self::assertSame('x', $builds->build('x', [], 1)['theme']);
        } finally {
            $files->remove();
        }
    }

    private function render(string $template): string
    {
        $twig = new Environment(new ArrayLoader(['t' => $template]), ['strict_variables' => true]);
        $twig->addExtension(new ThemeDataExtension(
            function (int $limit): array {
                $this->calls['events'][] = $limit;

                return [['title' => 'Now', 'url' => '/a', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-09'],
                    ['title' => 'Soon', 'url' => '/b', 'starts_on' => '2026-12-08', 'ends_on' => '2026-12-08'],
                    ['title' => 'Later', 'url' => '/c', 'starts_on' => '2027-01-05', 'ends_on' => '2027-01-05']];
            },
            function (int $limit): array {
                $this->calls['online'][] = $limit;

                return [['username' => 'Mira', 'url' => '/m'], ['username' => 'Tomas', 'url' => '/t'],
                    ['username' => 'Aylin', 'url' => '/y']];
            },
            function (): array {
                $this->calls['stats'][] = 1;

                return ['threads' => 4, 'posts' => 9, 'members' => 2];
            },
            static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-06', new DateTimeZone('UTC')),
            function (int $limit, bool $solved): array {
                $this->calls['popular'][] = [$limit, $solved];

                return array_map(static fn(int $i): array => ['title' => 'Thread ' . $i, 'url' => '/t/' . $i,
                    'forum' => 'Help', 'forum_url' => '/f', 'replies' => 3, 'views' => 101 - $i, 'solved' => true,
                    'last_post_at' => '2026-12-05 10:00:00.000000'], range(1, 12));
            },
            function (int $limit): array {
                $this->calls['unanswered'][] = $limit;

                return array_map(static fn(int $i): array => ['title' => 'Open ' . $i, 'url' => '/o/' . $i,
                    'forum' => 'Help', 'forum_url' => '/f', 'replies' => 0, 'views' => 1, 'solved' => false,
                    'last_post_at' => null], range(1, 4));
            },
        ));

        return $twig->render('t');
    }

    private function database(): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE threads (id INT, forum_id INT, title TEXT, slug TEXT, status TEXT, '
            . 'deleted_at TEXT)');
        $db->executeStatement('CREATE TABLE thread_events (thread_id INT, starts_on TEXT, ends_on TEXT)');
        $db->executeStatement('CREATE TABLE forum_statistics (forum_id INT, thread_count INT, post_count INT)');
        $threads = [[1, 1, 'Final', 'visible', null], [2, 1, 'Meetup', 'visible', null],
            [3, 2, 'Hidden forum', 'visible', null], [4, 1, 'Deleted', 'visible', '2026-01-01'],
            [5, 1, 'Pending', 'pending', null], [6, 1, 'Past', 'visible', null]];
        foreach ($threads as [$id, $forum, $title, $status, $deleted]) {
            $db->insert('threads', ['id' => $id, 'forum_id' => $forum, 'title' => $title, 'slug' => null,
                'status' => $status, 'deleted_at' => $deleted]);
        }
        $events = [[1, '2026-12-07', '2026-12-07'], [2, '2026-12-20', '2026-12-21'], [3, '2026-12-08', '2026-12-08'],
            [4, '2026-12-09', '2026-12-09'], [5, '2026-12-09', '2026-12-09'], [6, '2026-11-01', '2026-11-02']];
        foreach ($events as $event) {
            $db->insert('thread_events', ['thread_id' => $event[0], 'starts_on' => $event[1], 'ends_on' => $event[2]]);
        }
        $db->insert('forum_statistics', ['forum_id' => 1, 'thread_count' => 3, 'post_count' => 10]);
        $db->insert('forum_statistics', ['forum_id' => 2, 'thread_count' => 7, 'post_count' => 70]);

        return $db;
    }
}
