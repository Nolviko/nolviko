<?php

declare(strict_types=1);

namespace Nolviko\Tests\Contract;

use Nolviko\Core\Config\RegistrationRules;
use Nolviko\Core\Locale\TranslatorFactory;
use Nolviko\Core\Routing\CompiledRoutes;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\Router;
use Nolviko\Core\View\TwigFactory;
use Nolviko\Modules\Admin\Http\AdminNavigation;
use PHPUnit\Framework\TestCase;

/**
 * 2026-11-29 (owner rule: every setting from the panel): `/admin/registration` is an HTTPS-only GET/POST form with a
 * CSRF field, a label in every shipped language for each setting, and pinned (`config/local.php`) fields disabled.
 */
final class RegistrationSettingsContractTest extends TestCase
{
    public function testTheRouteAcceptsTheFormOverHttpsOnly(): void
    {
        $route = array_values(array_filter(
            CoreRoutes::definitions(),
            static fn($definition): bool => $definition->name === CoreRoutes::ADMIN_REGISTRATION,
        ))[0];

        self::assertSame('/admin/registration', $route->path);
        self::assertSame(['GET', 'POST', 'HEAD'], $route->methods, 'HEAD is added to every GET route');
        self::assertTrue($route->requiresHttps);
    }

    public function testEverySettingHasALabelInEveryShippedLanguage(): void
    {
        foreach (['en', 'tr'] as $locale) {
            $translator = TranslatorFactory::create(dirname(__DIR__, 2) . '/translations', $locale);

            foreach (RegistrationRules::SETTING_KEYS as $key) {
                $id = 'admin.site.field.' . str_replace('.', '_', $key);
                self::assertTrue($translator->has($id), $locale . ': ' . $id);
            }
        }
    }

    public function testThePageIsACsrfProtectedFormWithPinnedFieldsReadOnly(): void
    {
        $app = dirname(__DIR__, 2);
        $translator = TranslatorFactory::create($app . '/translations', 'en');
        $router = new Router(CompiledRoutes::compile(CoreRoutes::definitions()));
        $field = static fn(string $key, string $type, bool $pinned): array => [
            'key' => $key, 'id' => 'setting-' . str_replace('.', '-', $key), 'label' => $key, 'hint' => '',
            'type' => $type, 'value' => $pinned ? '600' : '', 'min' => 0, 'max' => 86400, 'pinned' => $pinned,
            'default' => 'verify', 'options' => $type === 'enum'
                ? [['value' => 'verify', 'label' => 'Verify'], ['value' => 'open', 'label' => 'Open']] : [],
        ];
        $html = TwigFactory::create($app, $app . '/no-storage', $translator)->render('admin/registration.twig', [
            'title' => 'Registration',
            'nav' => AdminNavigation::items($router, $translator, CoreRoutes::ADMIN_REGISTRATION),
            'action' => '/admin/registration',
            'fields' => [
                $field('registration.mode', 'enum', false),
                $field('registration.ip_interval_seconds', 'int', true),
            ],
            'error' => null, 'notice' => null, 'fresh' => true, 'reauth_url' => '/admin/reauth',
            'csrf_field' => '_csrf', 'csrf_token' => 'token-value', 'queue_url' => '/moderation', 'approval' => false,
        ]);

        self::assertStringContainsString('<form method="post" action="/admin/registration">', $html);
        self::assertStringContainsString('name="_csrf" value="token-value"', $html);
        self::assertMatchesRegularExpression(
            '~<select id="setting-registration-mode" name="setting\[registration\.mode\]">~',
            $html,
        );
        self::assertMatchesRegularExpression(
            '~name="setting\[registration\.ip_interval_seconds\]"[^>]* value="600"[^>]* disabled>~',
            $html,
        );
        self::assertStringContainsString($translator->translate('admin.site.pinned'), $html);
    }
}
