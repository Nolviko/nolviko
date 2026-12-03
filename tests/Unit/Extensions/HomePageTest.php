<?php

declare(strict_types=1);

namespace Nolviko\Tests\Unit\Extensions;

use Nolviko\Core\Extensions\ExtensionRegistry;
use Nolviko\Core\Routing\CoreRoutes;
use PHPUnit\Framework\TestCase;

final class HomePageTest extends TestCase
{
    public function testBoardMovesOnlyWhileAnExtensionProvidesTheHomePage(): void
    {
        $registry = new ExtensionRegistry();
        self::assertSame(CoreRoutes::HOME, $registry->boardRoute());

        $registry->homePage = ['acme/portal', static fn(): null => null];
        self::assertSame(CoreRoutes::FORUM_INDEX, $registry->boardRoute());
    }
}
