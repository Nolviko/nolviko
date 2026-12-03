<?php

declare(strict_types=1);

namespace Nolviko\Tests\Unit\Extensions;

use Nolviko\Core\Container\ContainerBuilder;
use Nolviko\Core\Extensions\ExtensionContext;
use Nolviko\Core\Extensions\ExtensionFailure;
use Nolviko\Core\Extensions\ExtensionManifest;
use Nolviko\Core\Extensions\ExtensionRegistry;
use Nolviko\Core\Routing\RouteDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ShortPathTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function paths(): iterable
    {
        yield 'official name' => ['nolviko/resources', '/resources/', true];
        yield 'another name' => ['nolviko/resources', '/shop/', false];
        yield 'name as a prefix' => ['nolviko/resources', '/resources-x/', false];
        yield 'core path' => ['nolviko/threads', '/threads/mine/', false];
        yield 'folder' => ['nolviko/storage', '/storage/x/', false];
        yield 'other vendor' => ['acme/resources', '/resources/', false];
    }

    #[DataProvider('paths')]
    public function testOnlyOfficialExtensionsMayUseTheirOwnFreeName(string $id, string $path, bool $allowed): void
    {
        $prefix = str_replace('/', '.', $id);
        $manifest = ExtensionManifest::parse(json_encode(['id' => $id, 'name' => 'Test', 'version' => '1.0.0',
            'api' => 1, 'engine' => '^1.5', 'php' => '>=8.2', 'license' => 'MIT', 'providers' => ['src/Provider.php'],
            'routes' => [$prefix . '.list'], 'permissions' => [$prefix . '.view']], JSON_THROW_ON_ERROR));
        $registry = new ExtensionRegistry();
        $context = new ExtensionContext($manifest, new ContainerBuilder(), $registry);
        if (!$allowed) {
            $this->expectException(ExtensionFailure::class);
        }
        $context->route(new RouteDefinition($prefix . '.list', $path, ['GET']), $prefix . '.view', static fn() => null);

        self::assertArrayHasKey($prefix . '.list', $registry->routes);
    }
}
