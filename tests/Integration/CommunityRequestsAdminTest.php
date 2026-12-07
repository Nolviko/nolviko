<?php

declare(strict_types=1);

namespace Nolviko\Tests\Integration;

use Doctrine\DBAL\Connection;
use Nolviko\Core\Cache\CacheFactory;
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
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Core\View\ThemeBuildStore;
use Nolviko\Core\View\ThemeFeatures;
use Nolviko\Core\View\TwigFactory;
use Nolviko\Modules\Admin\Http\AdminSession;
use Nolviko\Modules\Admin\Http\CommunityRequestsAdminHandler;
use Nolviko\Modules\Admin\Infrastructure\ForumAdmin;
use Nolviko\Modules\Forums\Infrastructure\DbalForumRepository;
use Nolviko\Modules\Forums\Infrastructure\DbalForumTree;
use Nolviko\Modules\Forums\Infrastructure\ForumRequests;
use Nolviko\Modules\Groups\Domain\BuiltInGroup;
use Nolviko\Modules\Groups\Infrastructure\DbalUsergroupRepository;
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

/** Community requests (2026-12-07, ADR-047): the administrators' queue under Admin → Forums. */
final class CommunityRequestsAdminTest extends TestCase
{
    private Connection $db;

    private TemporaryDirectory $files;

    private SiteSettings $settings;

    private ForumRequests $requests;

    private ArraySession $session;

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
        foreach ([1 => 'Admin', 2 => 'Mira'] as $id => $name) {
            $this->db->insert('users', ['id' => $id, 'username' => $name, 'username_normalized' => strtolower($name),
                'email' => $name . '@example.test', 'email_normalized' => strtolower($name) . '@example.test',
                'password_hash' => 'unused', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        }
        $groups = new DbalUsergroupRepository($this->db);
        $groups->addMember(1, BuiltInGroup::Administrators->value);
        $groups->addMember(2, BuiltInGroup::Registered->value);
        $this->db->insert('forums', ['id' => 10, 'type' => 'category', 'title' => 'Communities',
            'slug' => 'communities', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('forums', ['id' => 11, 'type' => 'forum', 'title' => 'General', 'slug' => 'general',
            'parent_id' => 10, 'created_at' => $now, 'updated_at' => $now]);
        $this->files = new TemporaryDirectory();
        $this->files->write('app/themes/default/theme.json', '{"id":"default","parent":null}');
        $this->files->write('app/themes/hive/theme.json', '{"id":"hive","parent":"default",'
            . '"features":["community_requests"]}');
        $this->files->write('app/views/layouts/page.twig', '{% block content %}{% endblock %}');
        $this->files->writeCatalog('app/translations/en', 'core', ['core.title' => 'Fixture']);
        $this->files->write('storage/marker', 'fixture');
        $db = $this->db;
        $this->settings = new SiteSettings(static fn(): Connection => $db, (new CacheFactory($this->files->path))
            ->namespace('settings'));
        $this->requests = new ForumRequests(
            $this->db,
            new ForumAdmin(new DbalForumRepository($this->db), $this->db),
            $this->settings
        );
        $this->session = new ArraySession();
        $this->session->set('_user_id', 1);
    }

    protected function tearDown(): void
    {
        if (isset($this->files)) {
            $this->files->remove();
        }
    }

    public function testHiddenWhenDormantAndEmpty(): void
    {
        self::assertSame(Response::HTTP_NOT_FOUND, $this->get(false)->getStatusCode());
    }

    public function testQueueStaysWhilePendingAfterThemeSwitch(): void
    {
        $this->pending('Home Cooking');

        $response = $this->get(false);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('Home Cooking', (string) $response->getContent());
        self::assertStringContainsString('no longer offers', (string) $response->getContent());
    }

    public function testApproveFromPage(): void
    {
        $id = $this->pending('Home Cooking');
        $this->settings->save(['communities.category' => '10'], [], 1);

        $response = $this->post(['action' => 'approve', 'id' => (string) $id, 'title' => 'Home cooking',
            'description' => 'Recipes']);

        self::assertSame(Response::HTTP_SEE_OTHER, $response->getStatusCode());
        self::assertSame('approved', $this->requests->mine(2)[0]['status']);
        self::assertSame('Recipes', $this->db->fetchOne("SELECT description FROM forums WHERE title = 'Home cooking'"));
    }

    public function testRejectFromPage(): void
    {
        $id = $this->pending('Home Cooking');

        $this->post(['action' => 'reject', 'id' => (string) $id, 'note' => 'Use General']);

        self::assertSame(['rejected', 'Use General'], [$this->requests->mine(2)[0]['status'],
            $this->requests->mine(2)[0]['note']]);
    }

    public function testApproveWithoutCategoryShowsError(): void
    {
        $id = $this->pending('Home Cooking');

        $response = $this->post(['action' => 'approve', 'id' => (string) $id, 'title' => 'Home Cooking']);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertStringContainsString('Choose the category', (string) $response->getContent());
    }

    public function testSettingsSaved(): void
    {
        $this->post(['action' => 'settings', 'category' => '10', 'monthly_limit' => '5']);

        self::assertSame(['10', '5'], [$this->settings->get('communities.category'),
            $this->settings->get('communities.monthly_limit')]);
    }

    public function testSimilarNameWarning(): void
    {
        $this->pending('General chat');

        self::assertStringContainsString('General', (string) $this->get(true)->getContent());
        self::assertStringContainsString('looks like', (string) $this->get(true)->getContent());
    }

    public function testStaleTokenRefused(): void
    {
        $id = $this->pending('Home Cooking');

        $response = $this->handler(true)->handle(Request::create('/admin/forums/requests', 'POST', [
            'action' => 'reject', 'id' => (string) $id, CsrfTokens::FIELD => 'stale']), []);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
        self::assertSame('pending', $this->requests->mine(2)[0]['status']);
    }

    private function pending(string $title): int
    {
        $catalog = PermissionCatalog::core();
        $member = (new PermissionResolver(
            $catalog,
            new DbalPermissionRuleStore($this->db, $catalog),
            new DbalForumTree($this->db)
        ))->user(2, [BuiltInGroup::Registered->value]);

        return $this->requests->submit($member, $title, '', '');
    }

    private function get(bool $on): Response
    {
        return $this->handler($on)->handle(Request::create('/admin/forums/requests'), []);
    }

    /** @param array<string, string> $fields */
    private function post(array $fields): Response
    {
        return $this->handler(true)->handle(Request::create('/admin/forums/requests', 'POST', $fields + [
            CsrfTokens::FIELD => (new CsrfTokens($this->session))->token()]), []);
    }

    private function handler(bool $on): CommunityRequestsAdminHandler
    {
        $builds = new ThemeBuildStore($this->files->path . '/app', $this->files->path . '/storage');
        $wanted = $on ? 'hive' : 'default';
        if (($builds->active()['theme'] ?? 'default') !== $wanted) {
            $builds->publish(1, $builds->build($wanted, [], 1)['build']);
        }
        $catalog = PermissionCatalog::core();

        return new CommunityRequestsAdminHandler(
            $this->requests,
            new ThemeFeatures($builds),
            new DbalForumRepository($this->db),
            $this->settings,
            new RequestSubject(
                new AuthSession(
                    $this->session,
                    new CsrfTokens($this->session),
                    new MemoryUsers(),
                    new ResponseCookies()
                ),
                new DbalUsergroupRepository($this->db),
                new PermissionResolver(
                    $catalog,
                    new DbalPermissionRuleStore($this->db, $catalog),
                    new DbalForumTree($this->db)
                ),
            ),
            new AdminSession($this->session),
            new CsrfTokens($this->session),
            self::translator(),
            self::views(),
            new Router(CompiledRoutes::compile(CoreRoutes::definitions())),
            new ErrorResponder(self::translator()),
        );
    }

    private static function translator(): MessageTranslator
    {
        return TranslatorFactory::create(dirname(__DIR__, 2) . '/translations', 'en');
    }

    private static function views(): TemplateRenderer
    {
        return TwigFactory::create(dirname(__DIR__, 2), sys_get_temp_dir() . '/nolviko-no-storage', self::translator());
    }
}
