<?php

declare(strict_types=1);

namespace Nolviko\Tests\Unit\View;

use Nolviko\Core\View\TemplateException;
use Nolviko\Core\View\ThemeBuildStore;
use Nolviko\Core\View\ThemeDataExtension;
use Nolviko\Core\View\ThemeFeatures;
use Nolviko\Core\View\ThemeManifest;
use Nolviko\Tests\Support\TemporaryDirectory;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/** Theme API 1.3 (2026-12-07): a published theme switches on dormant core features listed in theme.json. */
final class ThemeFeaturesTest extends TestCase
{
    private TemporaryDirectory $files;

    private ThemeBuildStore $builds;

    protected function setUp(): void
    {
        $this->files = new TemporaryDirectory();
        $this->files->write('app/themes/default/theme.json', '{"id":"default","parent":null}');
        $this->files->write('app/views/layouts/page.twig', '<h1>{{ title }}</h1>{% block content %}{% endblock %}');
        $this->files->writeCatalog('app/translations/en', 'core', ['core.title' => 'Fixture']);
        $this->files->write('storage/marker', 'fixture');
        $this->files->write('app/themes/hive/theme.json', '{"id":"hive","parent":"default",'
            . '"features":["community_requests"]}');
        $this->files->write('app/themes/child/theme.json', '{"id":"child","parent":"hive"}');
        $this->files->write('app/themes/plain/theme.json', '{"id":"plain","parent":"default"}');
        $this->builds = new ThemeBuildStore($this->files->path . '/app', $this->files->path . '/storage');
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    public function testOneTwoManifestHasNoFeatures(): void
    {
        self::assertSame([], ThemeManifest::parse('{"id":"x","parent":"default"}', 'x')->data['features']);
    }

    public function testUnknownFeatureFailsBuild(): void
    {
        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('theme_feature_unknown');
        ThemeManifest::parse('{"id":"x","parent":"default","features":["mind_reading"]}', 'x');
    }

    public function testFeaturesMustBeAList(): void
    {
        $this->expectExceptionMessage('theme_manifest_invalid:x');
        ThemeManifest::parse('{"id":"x","parent":"default","features":"community_requests"}', 'x');
    }

    public function testFeaturesAreUnionOfChain(): void
    {
        $build = $this->builds->get($this->builds->build('child', [], 1)['build']);

        self::assertSame(['community_requests'], $build['features']);
    }

    public function testBuildDataHasNoFeaturesKeyWithoutFeatures(): void
    {
        // Builds of 1.0-1.2 themes keep the same data, so their build hashes do not change.
        self::assertArrayNotHasKey('features', $this->builds->get($this->builds->build('plain', [], 1)['build']));
    }

    public function testOnlyThePublishedBuildSwitchesFeatures(): void
    {
        $features = new ThemeFeatures($this->builds);
        $draft = $this->builds->build('hive', [], 1);
        self::assertFalse($features->has('community_requests'), 'a draft or preview switches nothing');

        $this->builds->publish(1, $draft['build']);

        self::assertTrue((new ThemeFeatures($this->builds))->has('community_requests'));
        self::assertFalse((new ThemeFeatures($this->builds))->has('mind_reading'));
    }

    public function testTwigThemeFeature(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ theme_feature("community_requests") ? "on" : "off" }}'
            . '{{ theme_feature("other") ? "on" : "off" }}']));
        $twig->addExtension(new ThemeDataExtension(
            static fn(int $limit): array => [],
            static fn(int $limit): array => [],
            static fn(): array => [],
            features: static fn(string $name): bool => $name === 'community_requests',
        ));

        self::assertSame('onoff', $twig->render('t'));
        $empty = new Environment(new ArrayLoader(['t' => '{{ theme_feature("community_requests") ? "on" : "off" }}']));
        $empty->addExtension(ThemeDataExtension::empty());
        self::assertSame('off', $empty->render('t'));
    }

    public function testRequestUrlNullWhenDormant(): void
    {
        $template = '{{ community_request_url() ?? "none" }}';
        $on = new Environment(new ArrayLoader(['t' => $template]));
        $on->addExtension(new ThemeDataExtension(
            static fn(int $limit): array => [],
            static fn(int $limit): array => [],
            static fn(): array => [],
            requestUrl: static fn(): ?string => '/communities/new',
        ));
        $off = new Environment(new ArrayLoader(['t' => $template]));
        $off->addExtension(ThemeDataExtension::empty());

        self::assertSame('/communities/new', $on->render('t'));
        self::assertSame('none', $off->render('t'));
    }
}
