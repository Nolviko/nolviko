<?php

declare(strict_types=1);

namespace Nolviko\Tests\Unit\Extensions;

use Nolviko\Core\Extensions\SitemapRules;
use PHPUnit\Framework\TestCase;

final class SitemapRulesTest extends TestCase
{
    public function testSeveralExtensionsRulesAreAddedUp(): void
    {
        $rules = (new SitemapRules([1], [5], true, false, ['https://a.test/x']))
            ->with(new SitemapRules([1, 2], [], false, true, ['https://a.test/x', 'https://a.test/y']));

        self::assertSame([1, 2], $rules->excludedForums);
        self::assertSame([5], $rules->excludedThreads);
        self::assertFalse($rules->tags);
        self::assertFalse($rules->forums);
        self::assertSame(['https://a.test/x', 'https://a.test/y'], $rules->extraUrls);
    }
}
