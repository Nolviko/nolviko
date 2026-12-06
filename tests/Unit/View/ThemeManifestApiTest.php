<?php

declare(strict_types=1);

namespace Nolviko\Tests\Unit\View;

use Nolviko\Core\View\TemplateException;
use Nolviko\Core\View\ThemeBuildStore;
use Nolviko\Core\View\ThemeCompatibility;
use Nolviko\Core\View\ThemeManifest;
use Nolviko\Tests\Support\TemporaryDirectory;
use PHPUnit\Framework\TestCase;

/** Theme API 1.1 (2026-12-06): requires, settings and translations in theme.json; 1.0 manifests unchanged. */
final class ThemeManifestApiTest extends TestCase
{
    private TemporaryDirectory $files;

    protected function setUp(): void
    {
        $this->files = new TemporaryDirectory();
        $this->files->write('app/themes/default/theme.json', '{"id":"default","parent":null}');
        $this->files->write('app/views/layouts/page.twig', '<h1>{{ title }}</h1>{% block content %}{% endblock %}');
        $this->files->writeCatalog('app/translations/en', 'core', ['core.title' => 'Fixture']);
        $this->files->write('app/config/release-compatibility.json', '{"version":"1.0.0-rc.4"}');
        $this->files->write('storage/marker', 'fixture');
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    public function testOneZeroManifestStillParses(): void
    {
        $manifest = ThemeManifest::parse('{"id":"lumen","parent":"default","version":"1.0.4","engine":1,'
            . '"minimum_php":"8.2.35","assets":["lumen.css"],"slots":[],"upstream":{}}', 'lumen');

        self::assertArrayNotHasKey('requires', $manifest->data);
        self::assertSame([], $manifest->data['settings']);
        self::assertSame([], $manifest->data['translations']);
        self::assertTrue($manifest->satisfiedBy('1.0.0-rc.3'));
    }

    public function testRequiresMustBeAConstraint(): void
    {
        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('theme_manifest_invalid:x');
        ThemeManifest::parse('{"id":"x","parent":"default","requires":"soon"}', 'x');
    }

    public function testTranslationsOnlyEnAndTr(): void
    {
        self::assertSame(['en', 'tr'], ThemeManifest::parse(
            '{"id":"x","parent":"default","translations":["en","tr"]}',
            'x'
        )->data['translations']);
        $this->expectExceptionMessage('theme_manifest_invalid:x');
        ThemeManifest::parse('{"id":"x","parent":"default","translations":["de"]}', 'x');
    }

    public function testSettingsMustBeAnObject(): void
    {
        $this->expectExceptionMessage('theme_manifest_invalid:x');
        ThemeManifest::parse('{"id":"x","parent":"default","settings":"on"}', 'x');
    }

    public function testCoreVersionIsReadFromTheReleaseFile(): void
    {
        self::assertSame('1.0.0-rc.4', ThemeCompatibility::coreVersion($this->files->path . '/app'));
        self::assertNull(ThemeCompatibility::coreVersion($this->files->path . '/missing'));
    }

    public function testTooNewThemeIsRefusedAtBuild(): void
    {
        $this->files->write('app/themes/x/theme.json', '{"id":"x","parent":"default","requires":">=9.0.0"}');
        $builds = new ThemeBuildStore($this->files->path . '/app', $this->files->path . '/storage');

        $this->expectExceptionMessage('theme_core_too_old');
        $builds->build('x', [], 1);
    }

    public function testThemeForThisCoreBuilds(): void
    {
        $this->files->write('app/themes/x/theme.json', '{"id":"x","parent":"default","requires":">=1.0.0-rc.4"}');
        $builds = new ThemeBuildStore($this->files->path . '/app', $this->files->path . '/storage');

        self::assertSame('x', $builds->build('x', [], 1)['theme']);
    }
}
