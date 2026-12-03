<?php

declare(strict_types=1);

namespace Nolviko\Tests\Unit\Routing;

use Nolviko\Core\Routing\CanonicalRedirectException;
use Nolviko\Core\Routing\CompiledRoutes;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** ADR-043: public pages use XenForo-style addresses; older addresses lead to them. */
final class XenForoAddressesTest extends TestCase
{
    /** @return list<array{string, array<string, string>, string}> */
    public static function addresses(): array
    {
        return [
            [CoreRoutes::THREAD_SHOW, ['slug' => 'merhaba-dunya', 'thread' => '5'], '/threads/merhaba-dunya.5/'],
            [CoreRoutes::THREAD_PAGE, ['slug' => 'a', 'thread' => '5', 'page' => '2'], '/threads/a.5/page-2'],
            [CoreRoutes::FORUM_SHOW, ['forum' => '3'], '/forums/haberler.3/'],
            [CoreRoutes::MEMBER_SHOW, ['slug' => 'caner', 'user' => '1'], '/members/caner.1/'],
            [CoreRoutes::COMMUNITY, ['section' => 'members'], '/members/'],
            [CoreRoutes::COMMUNITY, ['section' => 'online'], '/online/'],
            [CoreRoutes::COMMUNITY, ['section' => 'notifications'], '/account/alerts'],
            [CoreRoutes::TAG_SHOW, ['tag' => 'php'], '/tags/php/'],
            [CoreRoutes::GALLERY, [], '/media/'],
            [CoreRoutes::GALLERY_ITEM, ['item' => '4'], '/media/4/'],
        ];
    }

    /** @param array<string, string> $parameters */
    #[DataProvider('addresses')]
    public function testAddressesRoundTrip(string $route, array $parameters, string $expected): void
    {
        $router = self::router();

        self::assertSame($expected, $router->generate($route, $parameters));
        self::assertArrayNotHasKey('_alias_of', $router->match(Request::create($expected)));
    }

    public function testAForumWithoutAKnownSlugUsesItsNumber(): void
    {
        self::assertSame('/forums/9', self::router()->generate(CoreRoutes::FORUM_SHOW, ['forum' => '9']));
    }

    public function testAMissingSlashRedirects(): void
    {
        try {
            self::router()->match(Request::create('/tags/php?x=1'));
            self::fail('redirect expected');
        } catch (CanonicalRedirectException $redirect) {
            self::assertSame('/tags/php/?x=1', $redirect->location);
        }
    }

    public function testOldAddressesAreAliases(): void
    {
        foreach (
            ['/threads/merhaba-5' => CoreRoutes::THREAD_SHOW, '/threads/a-5/page-2' => CoreRoutes::THREAD_PAGE,
            '/gallery' => CoreRoutes::GALLERY, '/gallery/images/4' => CoreRoutes::GALLERY_ITEM] as $path => $target
        ) {
            self::assertSame($target, self::router()->match(Request::create($path))['_alias_of']);
        }

        self::assertSame(CoreRoutes::FORUM_ID, self::router()->match(Request::create('/forums/3'))['_route']);
    }

    private static function router(): Router
    {
        return new Router(
            CompiledRoutes::compile(CoreRoutes::definitions()),
            forumSlugs: static fn(): array => [3 => 'haberler'],
        );
    }
}
