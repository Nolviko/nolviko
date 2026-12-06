<?php

declare(strict_types=1);

namespace Nolviko\Tests\Unit\View;

use Nolviko\Core\Http\ThemeFileHandler;
use Nolviko\Core\View\TemplateException;
use Nolviko\Core\View\ThemeAssetBuilder;
use Nolviko\Core\View\ThemeBuildStore;
use Nolviko\Tests\Support\TemporaryDirectory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** Theme API 1.1 (2026-12-06): theme fonts and images served by content hash; `files/` URLs in theme CSS. */
final class ThemeFileServingTest extends TestCase
{
    private const PNG = "\x89PNG\r\n\x1a\n";

    private TemporaryDirectory $files;

    private ThemeBuildStore $builds;

    protected function setUp(): void
    {
        $this->files = new TemporaryDirectory();
        $this->files->write('app/themes/default/theme.json', '{"id":"default","parent":null}');
        $this->files->write('app/views/layouts/page.twig', '{% block content %}{% endblock %}');
        $this->files->writeCatalog('app/translations/en', 'core', ['core.title' => 'Fixture']);
        $this->files->write('storage/marker', 'fixture');
        $this->builds = new ThemeBuildStore($this->files->path . '/app', $this->files->path . '/storage');
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    public function testCssFileUrlIsRewritten(): void
    {
        $sha = str_repeat('a', 64);
        $css = ThemeAssetBuilder::build(
            'x.css',
            "b{background:url('files/hero.webp')}i{background:url(files/hero.webp)}",
            ['hero.webp' => $sha . '.webp'],
        );

        self::assertSame(2, substr_count($css, 'url("' . ThemeAssetBuilder::FILES . '/' . $sha . '.webp")'));
    }

    public function testCssUnknownFileRefused(): void
    {
        $this->expectExceptionMessage('theme_asset_invalid');
        ThemeAssetBuilder::build('x.css', 'b{background:url("files/missing.png")}', []);
    }

    public function testRemoteUrlStillRefused(): void
    {
        $this->expectExceptionMessage('theme_asset_invalid');
        ThemeAssetBuilder::build('x.css', 'b{background:url(https://evil.test/a.png)}', ['a.png' => 'x.png']);
    }

    public function testBuildMapsNamesAndRewritesThemeCss(): void
    {
        $png = self::PNG . 'one';
        $this->theme('x', ['assets/logo.png' => $png, 'assets/x.css' => 'b{background:url("files/logo.png")}'], true);

        $build = $this->builds->get($this->builds->build('x', [], 1)['build']);
        $sha = hash('sha256', $png);

        self::assertSame(['logo.png' => $sha . '.png'], $build['file_names']);
        self::assertStringContainsString(ThemeAssetBuilder::FILES . '/' . $sha . '.png', $build['assets']['x/x.css']);
    }

    public function testHandlerServesWithImmutableCaching(): void
    {
        $png = self::PNG . 'served';
        $this->theme('x', ['assets/logo.png' => $png]);
        $this->builds->build('x', [], 1);
        $file = hash('sha256', $png) . '.png';

        $response = (new ThemeFileHandler($this->builds))->handle(Request::create('/theme-files/' . $file), [
            'file' => $file, '_route' => 'core.theme_file']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($png, $response->getContent());
        self::assertSame('image/png', $response->headers->get('Content-Type'));
        self::assertSame('immutable, max-age=31536000, public', $response->headers->get('Cache-Control'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testSvgGetsSandboxCsp(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1"/></svg>';
        $this->theme('x', ['assets/p.svg' => $svg]);
        $this->builds->build('x', [], 1);
        $file = hash('sha256', $svg) . '.svg';

        $response = (new ThemeFileHandler($this->builds))->handle(Request::create('/'), ['file' => $file]);

        self::assertSame('image/svg+xml', $response->headers->get('Content-Type'));
        self::assertSame(
            "default-src 'none'; style-src 'unsafe-inline'",
            $response->headers->get('Content-Security-Policy')
        );
    }

    public function testUnknownHashIs404(): void
    {
        $handler = new ThemeFileHandler($this->builds);

        self::assertSame(404, $handler->handle(Request::create('/'), ['file' => str_repeat('b', 64) . '.png'])
            ->getStatusCode());
        self::assertSame(404, $handler->handle(Request::create('/'), ['file' => '../build.json'])->getStatusCode());
    }

    public function testSameNameInTwoThemesKeepsBothFiles(): void
    {
        $one = self::PNG . 'one';
        $two = self::PNG . 'two';
        $this->theme('x', ['assets/logo.png' => $one]);
        $this->theme('y', ['assets/logo.png' => $two]);
        $this->builds->build('x', [], 1);
        $this->builds->build('y', [], 1);

        self::assertSame($one, $this->builds->servedFile(hash('sha256', $one) . '.png')['body'] ?? null);
        self::assertSame($two, $this->builds->servedFile(hash('sha256', $two) . '.png')['body'] ?? null);
    }

    public function testTextOnlyThemeBuildHasNoFileKeys(): void
    {
        $this->theme('x', []);

        self::assertArrayNotHasKey('files', $this->builds->get($this->builds->build('x', [], 1)['build']));
    }

    /** @param array<string, string> $files */
    private function theme(string $id, array $files, bool $css = false): void
    {
        $this->files->write('app/themes/' . $id . '/theme.json', '{"id":"' . $id . '","parent":"default"'
            . ($css ? ',"assets":["x.css"]' : '') . '}');
        foreach ($files as $name => $body) {
            $this->files->write('app/themes/' . $id . '/' . $name, $body);
        }
    }
}
