<?php

declare(strict_types=1);

namespace Nolviko\Tests\Integration;

use Doctrine\DBAL\Connection;
use Nolviko\Core\Cache\CacheFactory;
use Nolviko\Core\Cache\FileCache;
use Nolviko\Core\Config\Config;
use Nolviko\Core\Config\Secret;
use Nolviko\Core\Database\ConnectionFactory;
use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Http\ResponseCookies;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Locale\TranslatorFactory;
use Nolviko\Core\Routing\CompiledRoutes;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\Router;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Settings\SiteSettings;
use Nolviko\Core\View\ThemeBuildStore;
use Nolviko\Core\View\ThemeFeatures;
use Nolviko\Core\View\TwigFactory;
use Nolviko\Modules\Admin\Infrastructure\ForumAdmin;
use Nolviko\Modules\Community\Infrastructure\CommunityAccess;
use Nolviko\Modules\Community\Infrastructure\CommunityInteractions;
use Nolviko\Modules\Community\Infrastructure\CommunityNotifications;
use Nolviko\Modules\Community\Infrastructure\MemberProfiles;
use Nolviko\Modules\Forums\Http\CommunityRequestHandler;
use Nolviko\Modules\Forums\Http\CommunityRequestsHandler;
use Nolviko\Modules\Forums\Infrastructure\DbalForumRepository;
use Nolviko\Modules\Forums\Infrastructure\DbalForumTree;
use Nolviko\Modules\Forums\Infrastructure\ForumRequests;
use Nolviko\Modules\Groups\Domain\BuiltInGroup;
use Nolviko\Modules\Groups\Infrastructure\DbalUsergroupRepository;
use Nolviko\Modules\Permissions\Domain\ForumVisibility;
use Nolviko\Modules\Permissions\Domain\PermissionCatalog;
use Nolviko\Modules\Permissions\Domain\PermissionResolver;
use Nolviko\Modules\Permissions\Infrastructure\DbalPermissionRuleStore;
use Nolviko\Modules\Users\Http\AuthSession;
use Nolviko\Modules\Users\Http\RequestSubject;
use Nolviko\Tests\Support\ArraySession;
use Nolviko\Tests\Support\MemoryUsers;
use Nolviko\Tests\Support\TemporaryDirectory;
use Nolviko\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Community requests (2026-12-07, ADR-047): the member form and status list, gated on the theme feature. */
final class CommunityRequestPagesTest extends TestCase
{
    private Connection $db;

    private TemporaryDirectory $files;

    private ForumRequests $requests;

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
        $now = gmdate('Y-m-d H:i:s');
        $this->db->insert('users', ['id' => 2, 'username' => 'Mira', 'username_normalized' => 'mira',
            'email' => 'm@example.test', 'email_normalized' => 'm@example.test', 'password_hash' => 'unused',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        (new DbalUsergroupRepository($this->db))->addMember(2, BuiltInGroup::Registered->value);
        $this->files = new TemporaryDirectory();
        $this->files->write('app/themes/default/theme.json', '{"id":"default","parent":null}');
        $this->files->write('app/themes/hive/theme.json', '{"id":"hive","parent":"default",'
            . '"features":["community_requests"]}');
        $this->files->write('app/views/layouts/page.twig', '{% block content %}{% endblock %}');
        $this->files->writeCatalog('app/translations/en', 'core', ['core.title' => 'Fixture']);
        $this->files->write('storage/marker', 'fixture');
        $db = $this->db;
        $settings = new SiteSettings(static fn(): Connection => $db, (new CacheFactory($this->files->path))
            ->namespace('settings'));
        $this->requests = new ForumRequests(
            $this->db,
            new ForumAdmin(new DbalForumRepository($this->db), $this->db),
            $settings
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->files)) {
            $this->files->remove();
        }
    }

    public function testFormHiddenWhenDormant(): void
    {
        $response = $this->form(false, 2)->handle(Request::create('/communities/new'), []);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testGuestRedirectedToLogin(): void
    {
        $response = $this->form(true, null)->handle(Request::create('/communities/new'), []);

        self::assertSame(Response::HTTP_SEE_OTHER, $response->getStatusCode());
        self::assertSame('/login', $response->headers->get('Location'));
    }

    public function testFormShows(): void
    {
        $html = (string) $this->form(true, 2)->handle(Request::create('/communities/new'), [])->getContent();

        self::assertStringContainsString('name="title"', $html);
        self::assertStringContainsString('name="reason"', $html);
        self::assertStringContainsString('<h1>Suggest a community</h1>', $html);
    }

    public function testSubmitShowsPendingInOwnList(): void
    {
        $response = $this->form(true, 2)->handle(Request::create('/communities/new', 'POST', [
            'title' => 'Home Cooking', 'description' => 'Recipes', 'reason' => 'Nowhere to post them']), []);

        self::assertSame(Response::HTTP_SEE_OTHER, $response->getStatusCode());
        self::assertSame('/communities/requests', $response->headers->get('Location'));
        $html = (string) $this->list(true, 2)->handle(Request::create('/communities/requests'), [])->getContent();
        self::assertStringContainsString('Home Cooking', $html);
        self::assertStringContainsString('Waiting for review', $html);
    }

    public function testRefusalIsShownOnTheForm(): void
    {
        $this->form(true, 2)->handle(Request::create('/communities/new', 'POST', ['title' => 'Home Cooking']), []);

        $response = $this->form(true, 2)->handle(Request::create('/communities/new', 'POST', [
            'title' => 'Bikes']), []);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('already have a suggestion waiting', (string) $response->getContent());
    }

    public function testRevokedPermissionRefusedOnPost(): void
    {
        $this->db->insert('user_permission_overrides', ['user_id' => 2, 'permission_key' => 'forum.request',
            'value' => '0']);

        $response = $this->form(true, 2)->handle(Request::create('/communities/new', 'POST', [
            'title' => 'Bikes']), []);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM forum_requests'));
    }

    public function testOwnListStaysWhenDormant(): void
    {
        $this->form(true, 2)->handle(Request::create('/communities/new', 'POST', ['title' => 'Home Cooking']), []);

        $kept = $this->list(false, 2)->handle(Request::create('/communities/requests'), []);
        $this->db->executeStatement('DELETE FROM forum_requests');
        $gone = $this->list(false, 2)->handle(Request::create('/communities/requests'), []);

        self::assertSame(Response::HTTP_OK, $kept->getStatusCode());
        self::assertStringNotContainsString('/communities/new', (string) $kept->getContent());
        self::assertSame(Response::HTTP_NOT_FOUND, $gone->getStatusCode());
    }

    public function testNotificationVisibleAfterDecision(): void
    {
        $this->form(true, 2)->handle(Request::create('/communities/new', 'POST', ['title' => 'Home Cooking']), []);
        $id = (int) $this->db->fetchOne('SELECT id FROM forum_requests');
        $this->requests->reject(2, $id, 'Not now');
        $access = new CommunityAccess($this->db, new ForumVisibility(new FileCache(null), static fn(): int => 1));
        $notifications = new CommunityNotifications(
            $this->db,
            $access,
            new CommunityInteractions($this->db, $access, new MemberProfiles($this->db, $access)),
        );
        $catalog = PermissionCatalog::core();
        $member = (new PermissionResolver(
            $catalog,
            new DbalPermissionRuleStore($this->db, $catalog),
            new DbalForumTree($this->db)
        ))->user(2, [BuiltInGroup::Registered->value]);

        self::assertSame(['community_no'], array_column($notifications->page($member), 'kind'));
    }

    private function form(bool $on, ?int $user): CommunityRequestHandler
    {
        $session = $this->session($user);

        return new CommunityRequestHandler(
            self::translator(),
            self::views(),
            $this->subjects($session),
            $this->requests,
            $this->features($on),
            self::router(),
            new ErrorResponder(self::translator()),
            new CsrfTokens($session)
        );
    }

    private function list(bool $on, ?int $user): CommunityRequestsHandler
    {
        $session = $this->session($user);

        return new CommunityRequestsHandler(
            self::translator(),
            self::views(),
            $this->subjects($session),
            $this->requests,
            $this->features($on),
            self::router(),
            new ErrorResponder(self::translator())
        );
    }

    private function features(bool $on): ThemeFeatures
    {
        $builds = new ThemeBuildStore($this->files->path . '/app', $this->files->path . '/storage');
        $wanted = $on ? 'hive' : 'default';
        if (($builds->active()['theme'] ?? 'default') !== $wanted) {
            $builds->publish(1, $builds->build($wanted, [], 1)['build']);
        }

        return new ThemeFeatures($builds);
    }

    private function session(?int $user): ArraySession
    {
        $session = new ArraySession();
        if ($user !== null) {
            $session->set('_user_id', $user);
        }

        return $session;
    }

    private function subjects(ArraySession $session): RequestSubject
    {
        $catalog = PermissionCatalog::core();

        return new RequestSubject(
            new AuthSession($session, new CsrfTokens($session), new MemoryUsers(), new ResponseCookies()),
            new DbalUsergroupRepository($this->db),
            new PermissionResolver(
                $catalog,
                new DbalPermissionRuleStore($this->db, $catalog),
                new DbalForumTree($this->db)
            ),
        );
    }

    private static function translator(): MessageTranslator
    {
        return TranslatorFactory::create(dirname(__DIR__, 2) . '/translations', 'en');
    }

    private static function views(): \Nolviko\Core\View\TemplateRenderer
    {
        return TwigFactory::create(dirname(__DIR__, 2), sys_get_temp_dir() . '/nolviko-no-storage', self::translator());
    }

    private static function router(): Router
    {
        return new Router(CompiledRoutes::compile(CoreRoutes::definitions()));
    }
}
