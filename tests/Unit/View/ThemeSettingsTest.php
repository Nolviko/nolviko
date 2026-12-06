<?php

declare(strict_types=1);

namespace Nolviko\Tests\Unit\View;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Nolviko\Core\Cache\FileCache;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\View\TemplateException;
use Nolviko\Core\View\ThemeBuildStore;
use Nolviko\Core\View\ThemeMessages;
use Nolviko\Core\View\ThemeSettings;
use Nolviko\Core\View\ThemeSettingsSchema;
use Nolviko\Tests\Support\TemporaryDirectory;
use PHPUnit\Framework\TestCase;

/** Theme API 1.1 (2026-12-06): typed theme settings, stored per theme; theme translations over the core catalog. */
final class ThemeSettingsTest extends TestCase
{
    private const DECLARED = [
        'banner' => ['type' => 'boolean', 'default' => true, 'label' => 'theme.lobby.setting.banner'],
        'accent' => ['type' => 'choice', 'default' => 'red', 'options' => ['red', 'blue'],
            'label' => 'theme.lobby.setting.accent'],
        'motto' => ['type' => 'short_text', 'default' => '', 'label' => 'theme.lobby.setting.motto'],
        'glow' => ['type' => 'color', 'default' => '#ff4655', 'label' => 'theme.lobby.setting.glow'],
    ];

    public function testSchemaRejectsUnknownTypeAndForeignLabel(): void
    {
        self::assertCount(4, ThemeSettingsSchema::parse(self::DECLARED, 'lobby'));
        foreach (
            [['x' => ['type' => 'html', 'default' => '', 'label' => 'theme.lobby.x']],
                ['x' => ['type' => 'boolean', 'default' => true, 'label' => 'admin.x']],
                ['x' => ['type' => 'choice', 'default' => 'z', 'options' => ['a'], 'label' => 'theme.lobby.x']],
                ['Bad-Name' => ['type' => 'boolean', 'default' => true, 'label' => 'theme.lobby.x']]] as $declared
        ) {
            try {
                ThemeSettingsSchema::parse($declared, 'lobby');
                self::fail('accepted ' . json_encode($declared));
            } catch (TemplateException $error) {
                self::assertSame('theme_settings_invalid', $error->getMessage());
            }
        }
    }

    public function testDefaultsWithoutStoredValues(): void
    {
        $schema = ThemeSettingsSchema::parse(self::DECLARED, 'lobby');

        self::assertSame(
            ['banner' => true, 'accent' => 'red', 'motto' => '', 'glow' => '#ff4655'],
            ThemeSettingsSchema::values($schema, null)
        );
    }

    public function testStaleChoiceFallsBackToDefault(): void
    {
        $schema = ThemeSettingsSchema::parse(self::DECLARED, 'lobby');
        $stored = json_encode(['banner' => false, 'accent' => 'gold', 'motto' => 'GG', 'glow' => 'red', 'gone' => 1]);

        self::assertSame(
            ['banner' => false, 'accent' => 'red', 'motto' => 'GG', 'glow' => '#ff4655'],
            ThemeSettingsSchema::values($schema, (string) $stored)
        );
        self::assertSame(ThemeSettingsSchema::values($schema, null), ThemeSettingsSchema::values($schema, '{bad'));
    }

    public function testFormInputIsCleaned(): void
    {
        $schema = ThemeSettingsSchema::parse(self::DECLARED, 'lobby');

        self::assertSame(
            ['banner' => false, 'accent' => 'blue', 'motto' => 'Good game', 'glow' => '#00aa00'],
            ThemeSettingsSchema::clean($schema, ['accent' => 'blue', 'motto' => " Good game\n", 'glow' => '#00AA00'])
        );
        $this->expectExceptionMessage('theme_settings_invalid');
        ThemeSettingsSchema::clean($schema, ['glow' => 'javascript:x']);
    }

    public function testStoredValuesRoundTrip(): void
    {
        $db = $this->database();
        $settings = new ThemeSettings(static fn(): Connection => $db, new FileCache(null));

        self::assertNull($settings->stored('lobby'));
        $settings->save('lobby', ['banner' => false], 7);

        self::assertSame('{"banner":false}', $settings->stored('lobby'));
        self::assertSame('admin.theme_settings_changed', $db->fetchOne('SELECT action FROM audit_logs'));
        self::assertSame('{"banner":false}', (new ThemeSettings(static fn(): Connection => $db, new FileCache(null)))
            ->stored('lobby'));
    }

    public function testThemeMessagesResolveAndFallBack(): void
    {
        $core = new class implements MessageTranslator {
            public function translate(string $id, array $parameters = []): string
            {
                return 'core:' . $id;
            }

            public function has(string $id): bool
            {
                return $id === 'core.title';
            }

            public function locale(): string
            {
                return 'tr';
            }
        };
        $messages = new ThemeMessages($core, ['en' => ['theme.lobby.next' => 'Next event', 'theme.lobby.days' =>
            '{count, plural, one {in # day} other {in # days}}'], 'tr' => ['theme.lobby.next' => 'Sıradaki']]);

        self::assertSame('Sıradaki', $messages->translate('theme.lobby.next'));
        self::assertSame('in 3 days', $messages->translate('theme.lobby.days', ['count' => 3]));
        self::assertSame('core:core.title', $messages->translate('core.title'));
        self::assertTrue($messages->has('theme.lobby.days'));
        self::assertSame('tr', $messages->locale());
    }

    public function testBuildCarriesSchemaAndCheckedMessages(): void
    {
        $files = $this->themeFiles(['translations/en.json' => '{"theme.x.hello":"Hello"}']);
        $builds = new ThemeBuildStore($files->path . '/app', $files->path . '/storage');

        $build = $builds->get($builds->build('x', [], 1)['build']);

        self::assertSame(['banner'], array_keys($build['settings_schema']));
        self::assertSame(['en' => ['theme.x.hello' => 'Hello']], $build['messages']);
        $files->remove();
    }

    public function testForeignKeyPrefixRefused(): void
    {
        $files = $this->themeFiles(['translations/en.json' => '{"core.title":"Hijack"}']);
        $builds = new ThemeBuildStore($files->path . '/app', $files->path . '/storage');

        try {
            $this->expectExceptionMessage('theme_translation_invalid');
            $builds->build('x', [], 1);
        } finally {
            $files->remove();
        }
    }

    /** @param array<string, string> $extra */
    private function themeFiles(array $extra): TemporaryDirectory
    {
        $files = new TemporaryDirectory();
        $files->write('app/themes/default/theme.json', '{"id":"default","parent":null}');
        $files->write('app/views/layouts/page.twig', '{% block content %}{% endblock %}');
        $files->writeCatalog('app/translations/en', 'core', ['core.title' => 'Fixture']);
        $files->write('storage/marker', 'fixture');
        $files->write('app/themes/x/theme.json', '{"id":"x","parent":"default","translations":["en"],"settings":'
            . '{"banner":{"type":"boolean","default":true,"label":"theme.x.banner"}}}');
        foreach ($extra as $name => $body) {
            $files->write('app/themes/x/' . $name, $body);
        }

        return $files;
    }

    private function database(): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE settings (setting_key VARCHAR(190) PRIMARY KEY, setting_value TEXT, '
            . 'value_type VARCHAR(16), updated_at VARCHAR(32))');
        $db->executeStatement('CREATE TABLE audit_logs (actor_id INT, action VARCHAR(80), target_type VARCHAR(40), '
            . 'target_id INT, reason TEXT, details TEXT, created_at VARCHAR(32))');

        return $db;
    }
}
