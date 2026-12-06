<?php

declare(strict_types=1);

namespace Nolviko\Tests\Unit\View;

use Nolviko\Core\View\TemplateException;
use Nolviko\Core\View\ThemeArchive;
use Nolviko\Core\View\ThemeBuildStore;
use Nolviko\Core\View\ThemeFiles;
use Nolviko\Core\View\ThemeSvg;
use Nolviko\Tests\Support\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/** Theme API 1.1 (2026-12-06): fonts, images and checked SVG files in theme packages. */
final class ThemeFilesBinaryTest extends TestCase
{
    private const PNG = "\x89PNG\r\n\x1a\n";

    private const SVG = 'http://www.w3.org/2000/svg';

    private const XHTML = 'http://www.w3.org/1999/xhtml';

    private TemporaryDirectory $files;

    protected function setUp(): void
    {
        $this->files = new TemporaryDirectory();
        $this->files->write('app/themes/default/theme.json', '{"id":"default","parent":null}');
        $this->files->write('app/views/layouts/page.twig', '{% block content %}{% endblock %}');
        $this->files->writeCatalog('app/translations/en', 'core', ['core.title' => 'Fixture']);
        $this->files->write('storage/marker', 'fixture');
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    public function testFontAndImagesAreAccepted(): void
    {
        $bodies = ['assets/face.woff2' => 'wOF2' . str_repeat("\xff", 1020),
            'assets/hero.webp' => "RIFF\x10\x00\x00\x00WEBPVP8 " . str_repeat("\x00", 100),
            'assets/icon.png' => self::PNG . str_repeat("\x00", 100),
            'assets/photo.jpg' => "\xFF\xD8\xFF\xE0" . str_repeat("\x00", 100)];
        $this->theme($bodies);

        $read = ThemeFiles::read($this->files->path . '/app/themes/x');

        foreach ($bodies as $name => $body) {
            self::assertSame($body, $read[$name]);
            self::assertTrue(ThemeFiles::isBinary($name));
        }
        self::assertFalse(ThemeFiles::isBinary('assets/x.css'));
        self::assertSame(64, strlen(ThemeFiles::fingerprint($read)));
    }

    public function testTextOnlyFingerprintIsUnchanged(): void
    {
        $files = ['theme.json' => '{"id":"x"}', 'views/a.twig' => 'ç'];

        self::assertSame(hash('sha256', json_encode($files, JSON_THROW_ON_ERROR)), ThemeFiles::fingerprint($files));
    }

    public function testRenamedBinaryIsRefused(): void
    {
        $this->theme(['assets/face.woff2' => self::PNG . 'xx']);

        $this->expectExceptionMessage('theme_file_invalid');
        ThemeFiles::read($this->files->path . '/app/themes/x');
    }

    public function testBinaryOverLimitRefused(): void
    {
        $this->theme(['assets/big.png' => self::PNG . str_repeat("\x00", 600000)]);

        $this->expectExceptionMessage('theme_package_limit');
        ThemeFiles::read($this->files->path . '/app/themes/x');
    }

    public function testPlainSvgIsAccepted(): void
    {
        ThemeSvg::check('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><defs><linearGradient id="g"/>'
            . '</defs><rect fill="url(#g)" width="8" height="8"/><use href="#g"/></svg>');
        $this->theme(['assets/pattern.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1"/></svg>']);

        self::assertArrayHasKey('assets/pattern.svg', ThemeFiles::read($this->files->path . '/app/themes/x'));
    }

    /** @return array<string, array{string}> */
    public static function unsafeSvgs(): array
    {
        return ['script' => ['<svg><script>alert(1)</script></svg>'], 'handler' => ['<svg onload="x()"></svg>'],
            'remote' => ['<svg><image href="https://evil.test/a.png"/></svg>'],
            'xlink' => ['<svg><use xlink:href="data:image/svg+xml,x"/></svg>'],
            'css url' => ['<svg><rect style="fill:url(https://evil.test/x)"/></svg>'],
            'foreign' => ['<svg><foreignObject><p>x</p></foreignObject></svg>'],
            'not svg' => ['<html><body></body></html>'], 'entity' => ['<!DOCTYPE svg [<!ENTITY x "y">]><svg/>'],
            'prefixed script' => ['<svg xmlns="' . self::SVG . '"><x:script xmlns:x="' . self::SVG . '">'
                . 'alert(1)</x:script></svg>'],
            'xhtml script' => ['<svg xmlns="' . self::SVG . '"><h:script xmlns:h="' . self::XHTML . '">'
                . 'alert(1)</h:script></svg>'],
            'foreign iframe' => ['<svg xmlns="' . self::SVG . '"><s:foreignObject xmlns:s="' . self::SVG . '">'
                . '<h:iframe xmlns:h="' . self::XHTML . '" src="https://evil.test"/></s:foreignObject></svg>'],
            'animate motion' => ['<svg xmlns="http://www.w3.org/2000/svg"><animateMotion dur="1s"/></svg>'],
            'style element' => ['<svg xmlns="http://www.w3.org/2000/svg"><style>@import "x.css";</style></svg>'],
            'broken xml' => ['<svg xmlns="http://www.w3.org/2000/svg"><g></svg>']];
    }

    #[DataProvider('unsafeSvgs')]
    public function testSvgWithScriptIsRefused(string $svg): void
    {
        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('theme_svg_invalid');
        ThemeSvg::check($svg);
    }

    public function testTranslationFilesAccepted(): void
    {
        $this->theme(['translations/en.json' => '{"theme.x.hello":"Hello"}']);

        self::assertArrayHasKey('translations/en.json', ThemeFiles::read($this->files->path . '/app/themes/x'));
        $this->expectExceptionMessage('theme_path_invalid');
        ThemeFiles::assertName('translations/de.json');
    }

    public function testArchiveImportKeepsBinaryAndRefusesUnsafeSvg(): void
    {
        $archive = new ThemeArchive(new ThemeBuildStore($this->files->path . '/app', $this->files->path . '/storage'));
        $png = self::PNG . str_repeat("\x01", 300000);

        self::assertSame('x', $archive->import($this->zip(['assets/big.png' => $png])));
        self::assertSame($png, file_get_contents($this->files->path . '/app/themes/x/assets/big.png'));

        $this->expectExceptionMessage('theme_svg_invalid');
        $archive->import($this->zip(['assets/bad.svg' => '<svg onload="x()"/>'], 'y'));
    }

    public function testArchiveImportAcceptsCssUsingItsOwnFiles(): void
    {
        $archive = new ThemeArchive(new ThemeBuildStore($this->files->path . '/app', $this->files->path . '/storage'));
        $zip = $this->zip(['assets/x.css' => 'b{background:url("files/p.svg")}',
            'assets/p.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>'], 'z', '"assets":["x.css"]');

        self::assertSame('z', $archive->import($zip));
    }

    /** @param array<string, string> $files */
    private function theme(array $files): void
    {
        $this->files->write('app/themes/x/theme.json', '{"id":"x","parent":"default"}');
        foreach ($files as $name => $body) {
            $this->files->write('app/themes/x/' . $name, $body);
        }
    }

    /** @param array<string, string> $files */
    private function zip(array $files, string $id = 'x', string $extra = ''): string
    {
        $path = $this->files->path . '/' . $id . '.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('theme.json', '{"id":"' . $id . '","parent":"default"' . ($extra === '' ? '' : ',' . $extra)
            . '}');
        foreach ($files as $name => $body) {
            $zip->addFromString($name, $body);
        }
        $zip->close();

        return $path;
    }
}
