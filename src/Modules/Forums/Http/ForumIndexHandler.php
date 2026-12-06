<?php

declare(strict_types=1);

namespace Nolviko\Modules\Forums\Http;

use Closure;
use Nolviko\Core\Http\ErrorReporter;
use Nolviko\Core\Http\RouteHandler;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\UrlGenerator;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Settings\SiteSettings;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Modules\Community\Infrastructure\SolvedThreadsReader;
use Nolviko\Modules\Forums\Domain\ForumIndex;
use Nolviko\Modules\Forums\Domain\ForumIndexEntry;
use Nolviko\Modules\Forums\Domain\ForumType;
use Nolviko\Modules\Permissions\Domain\ForumScope;
use Nolviko\Modules\Permissions\Domain\ForumVisibility;
use Nolviko\Modules\Permissions\Domain\SubjectPermissions;
use Nolviko\Modules\Threads\Domain\CreateThread;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The board index (M03.09): categories and forums the reader may see, with counters and last post, rendered
 * server-side in a fixed number of queries (subject, visibility scopes, one index query). Hidden forums are
 * absent; with none visible a translated empty state is shown.
 *
 * The site setting `home.layout` (2026-11-08) can turn the home page into the latest-discussions list
 * (DiscussionFeed); the forum tree read here then feeds its forum list and labels.
 */
final class ForumIndexHandler implements RouteHandler
{
    public function __construct(
        private readonly MessageTranslator $translator,
        private readonly TemplateRenderer $views,
        private readonly RequestSubject $subjects,
        private readonly ForumVisibility $visibility,
        private readonly ForumIndex $index,
        private readonly UrlGenerator $urls,
        private readonly ?SiteSettings $settings = null,
        private readonly ?DiscussionFeed $feed = null,
        private readonly ?CsrfTokens $csrf = null,
        private readonly ?Closure $birthdays = null,
        private readonly ?Closure $homePage = null,
        private readonly ?ErrorReporter $reporter = null,
        private readonly ?SolvedThreadsReader $solved = null,
    ) {
    }

    public function handle(Request $request, array $parameters): Response
    {
        $redirect = $this->boardRedirect((string) ($parameters['_route'] ?? ''));

        if ($redirect !== null) {
            return $redirect;
        }

        $board = ($parameters['_route'] ?? null) === CoreRoutes::FORUM_INDEX;
        $home = $board ? null : $this->extensionHome($request);

        if ($home !== null) {
            return $home;
        }

        $subject = $this->subjects->of($request);
        $readable = $this->visibility->readable($subject);
        $entries = $this->index->entries($this->visibility->visible($subject), $readable);

        if ($this->feed !== null && $this->settings?->get('home.layout') === 'discussions') {
            return $this->feed->respond(
                $request,
                $readable,
                $entries,
                $subject->userId,
                home: $board ? CoreRoutes::FORUM_INDEX : CoreRoutes::HOME,
            );
        }

        $html = $this->views->render('forums/index.twig', [
            'title' => $this->translator->translate('forums.index.title'),
            'search_url' => $this->urls->generate(CoreRoutes::SEARCH),
            'feed_url' => $this->urls->generate(CoreRoutes::FEED_LATEST),
            'forums' => $this->rows($entries, $subject, $readable),
            // Member tools (beta.18, roadmap 12/17/18): "mark all forums read", drafts and followed threads.
            'csrf_field' => CsrfTokens::FIELD,
            'csrf_token' => $subject->userId !== null && $this->csrf !== null ? $this->csrf->token() : null,
            // beta.18 roadmap 30: cached list of upcoming birthdays, empty while the site setting is off
            'birthdays' => $this->birthdayRows(),
        ]);

        // Personal (the new-thread links and the scope depend on the reader), so never shared caches.
        return new Response($html, Response::HTTP_OK, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-cache',
        ]);
    }

    /**
     * The board index is the home page (2026-11-07), so `/forums/` redirects there; while an extension provides the
     * home page (API 1.5.0) it is served at `/forums/`. Browsers must ask again, as the administrator can switch.
     */
    private function boardRedirect(string $route): ?Response
    {
        $target = match (true) {
            $route === CoreRoutes::FORUM_INDEX && $this->homePage === null => CoreRoutes::HOME,
            $route === CoreRoutes::FORUM_INDEX_OLD => $this->homePage === null
                ? CoreRoutes::HOME : CoreRoutes::FORUM_INDEX,
            default => null,
        };

        return $target === null ? null : new Response('', Response::HTTP_MOVED_PERMANENTLY, [
            'Location' => $this->urls->generate($target),
            'Cache-Control' => 'no-cache, private',
        ]);
    }

    /** The extension's home page; null (no extension, nothing to show or a failure) means the board index. */
    private function extensionHome(Request $request): ?Response
    {
        try {
            $response = $this->homePage === null ? null : ($this->homePage)($request);
        } catch (Throwable $failure) {
            // The board stays reachable, but the administrator must be able to see why the page is missing.
            $this->reporter?->report(bin2hex(random_bytes(8)), $failure, ['area' => 'extension_home_page']);

            return null;
        }

        return $response instanceof Response ? $response : null;
    }

    /**
     * Index rows (2026-11-09, as in vBulletin): a forum inside another forum is not a row of its own but a link
     * under its parent ("Subforums: …"); only categories and forums directly in a category or at the top level
     * are rows.
     *
     * @param list<ForumIndexEntry> $entries
     * @return list<ForumRowView>
     */
    private function rows(array $entries, SubjectPermissions $subject, ForumScope $readable): array
    {
        $types = [];
        $children = [];

        foreach ($entries as $entry) {
            $types[$entry->id] = $entry->type;
        }

        foreach ($entries as $entry) {
            if ($entry->parentId !== null && ($types[$entry->parentId] ?? null) === ForumType::Forum) {
                $children[$entry->parentId][] = ['title' => $entry->title,
                    'url' => $this->urls->generate(CoreRoutes::FORUM_SHOW, ['forum' => (string) $entry->id])];
            }
        }

        $rows = [];
        $shown = [];

        foreach ($entries as $entry) {
            if ($entry->parentId !== null && ($types[$entry->parentId] ?? null) === ForumType::Forum) {
                continue;
            }
            if ($entry->type === ForumType::Forum && $readable->contains($entry->id)) {
                $shown[] = $entry->id;
            }
        }

        // Theme API 1.2: solved counts of readable question forums, one grouped lookup for the page.
        $solved = $shown === [] ? [] : $this->solved?->counts($shown) ?? [];

        foreach ($entries as $entry) {
            if ($entry->parentId !== null && ($types[$entry->parentId] ?? null) === ForumType::Forum) {
                continue;
            }

            $rows[] = $this->row($entry, $subject, $children[$entry->id] ?? [], $solved[$entry->id] ?? null);
        }

        return $rows;
    }

    /** @param list<array{title: string, url: string}> $subforums */
    private function row(
        ForumIndexEntry $entry,
        SubjectPermissions $subject,
        array $subforums = [],
        ?int $solvedCount = null,
    ): ForumRowView {
        $forum = $entry->type === ForumType::Forum;
        $mayCreate = $forum && $subject->userId !== null && $subject->allows(CreateThread::CREATE, $entry->id);

        $link = $entry->type === ForumType::Link;

        return new ForumRowView(
            $entry->id,
            !$forum && !$link,
            $entry->title,
            $entry->depth,
            $entry->threadCount,
            $entry->postCount,
            $entry->lastPostAt,
            $entry->lastThreadTitle,
            $entry->lastPosterName,
            $mayCreate ? $this->urls->generate(CoreRoutes::THREAD_CREATE, ['forum' => (string) $entry->id]) : null,
            $forum ? $this->urls->generate(CoreRoutes::FORUM_SHOW, ['forum' => (string) $entry->id])
                : ($link ? $this->urls->generate(CoreRoutes::FORUM_LINK, ['forum' => (string) $entry->id]) : null),
            $entry->lastThreadId === null
                ? null
                : $this->urls->generate(
                    $entry->lastThreadSlug === null ? CoreRoutes::THREAD_ID : CoreRoutes::THREAD_SHOW,
                    ['thread' => (string) $entry->lastThreadId]
                        + ($entry->lastThreadSlug === null ? [] : ['slug' => $entry->lastThreadSlug]),
                ),
            $entry->description,
            $subforums,
            $entry->lastIsThreadStart,
            $solvedCount,
        );
    }

    /** @return list<array<string, mixed>> Upcoming birthdays with profile links (roadmap 30). */
    private function birthdayRows(): array
    {
        $rows = [];

        foreach ($this->birthdays === null ? [] : ($this->birthdays)() as $row) {
            $rows[] = $row + ['url' => $this->urls->generate(
                CoreRoutes::MEMBER_SHOW,
                ['slug' => CreateThread::slug((string) $row['username']), 'user' => (string) $row['id']],
            ),
                'today' => $row['day'] === gmdate('Y-m-d')];
        }

        return $rows;
    }
}
