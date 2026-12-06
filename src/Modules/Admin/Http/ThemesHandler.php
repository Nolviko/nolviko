<?php

declare(strict_types=1);

namespace Nolviko\Modules\Admin\Http;

use Nolviko\Core\Http\InstallerPage;
use Nolviko\Core\Http\RouteHandler;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\UrlGenerator;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Session\Session;
use Nolviko\Core\Updates\PackageAssetDownloader;
use Nolviko\Core\Updates\PackageUpdates;
use Nolviko\Core\View\TemplateException;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Core\View\ThemeArchive;
use Nolviko\Core\View\ThemeBuildStore;
use Nolviko\Core\View\ThemeCatalog;
use Nolviko\Core\View\ThemePresentation;
use Nolviko\Core\View\ThemeSettings;
use Nolviko\Core\View\ThemeSettingsSchema;
use Nolviko\Core\View\ThemeTokens;
use Nolviko\Modules\Admin\Infrastructure\DbalAdminAudit;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Fresh-admin, CSRF-protected theme workflow; imports are trusted source packages, never executable PHP. */
final readonly class ThemesHandler implements RouteHandler
{
    public function __construct(
        private ThemeBuildStore $builds,
        private ThemePresentation $presentation,
        private RequestSubject $subjects,
        private AdminSession $admin,
        private CsrfTokens $csrf,
        private Session $session,
        private TemplateRenderer $views,
        private MessageTranslator $translator,
        private UrlGenerator $urls,
        private ThemeArchive $archive,
        private DbalAdminAudit $audit,
        private ?PackageUpdates $updates = null,
        private ?PackageAssetDownloader $downloader = null,
        private ?ThemeSettings $themeSettings = null,
    ) {
    }

    /**
     * The published theme's declared settings with their current values, for the form (theme API 1.1).
     *
     * @return list<array{name: string, type: string, label: string, options: list<string>, value: bool|string}>
     */
    private function settingsForm(): array
    {
        $active = $this->builds->active();
        $schema = $active['settings_schema'] ?? [];
        if ($schema === [] || $this->themeSettings === null) {
            return [];
        }
        $values = ThemeSettingsSchema::values($schema, $this->themeSettings->stored((string) $active['theme']));
        $form = [];
        foreach ($schema as $name => $item) {
            $form[] = ['name' => $name, 'type' => $item['type'], 'label' => $item['label'],
                'options' => $item['options'] ?? [], 'value' => $values[$name]];
        }

        return $form;
    }

    /** @return array{repository: string, version: string, tag: string, asset: string, bytes: int}|null */
    private function updateFor(string $theme): ?array
    {
        try {
            $manifest = (new ThemeCatalog($this->builds->root . '/themes'))->manifest($theme);
        } catch (Throwable) {
            return null;
        }
        $repository = $manifest === null ? null
            : PackageUpdates::themeRepository($theme, $manifest->data['repository'] ?? null);

        return $this->updates === null || !is_string($repository) ? null : $this->updates->available(
            $repository,
            (string) $manifest->data['version'],
            PackageUpdates::themeAsset($theme),
        );
    }

    public function handle(Request $request, array $parameters): Response
    {
        $subject = $this->subjects->of($request);
        $owner = $subject->userId ?? 0;
        $error = null;
        $status = 200;
        $draft = null;
        $themes = [];
        $official = [];
        $warnings = [];
        $tokensInput = null;
        $selectedTheme = null;
        $notice = $this->session->get('_theme_notice:' . $owner);
        $this->session->remove('_theme_notice:' . $owner);
        try {
            if ($owner < 1 || !$subject->allows('admin.access')) {
                $status = 403;
                throw new TemplateException('theme_admin_denied');
            }
            $themes = array_map(
                fn(array $theme): array => $theme + [
                    'update' => ($theme['valid'] ?? false) && is_string($theme['id'] ?? null)
                        ? $this->updateFor($theme['id']) : null,
                ],
                (new ThemeCatalog($this->builds->root . '/themes'))->all(),
            );
            // Official themes not installed yet (beta.10 catalog).
            $installedThemes = array_column($themes, 'id');
            foreach (PackageUpdates::OFFICIAL_THEMES as $id => $spec) {
                $release = in_array($id, $installedThemes, true) || $this->updates === null ? null
                    : $this->updates->available($spec, '0.0.0', PackageUpdates::themeAsset($id));
                if ($release !== null) {
                    $official[] = ['id' => $id, 'version' => $release['version'], 'repository' => $spec,
                        'tag' => $release['tag']];
                }
            }
            $draft = $this->builds->draft($owner);
            if ($draft !== null) {
                $warnings = $this->builds->get($draft['build'])['warnings'];
            }
            if ($request->isMethod('POST')) {
                $input = $request->request->all();
                $text = static fn(string $key): string => is_string($input[$key] ?? null) ? $input[$key] : '';
                $tokensInput = is_string($input['tokens'] ?? null) && strlen($text('tokens')) <= 65536
                    && mb_check_encoding($text('tokens'), 'UTF-8')
                    ? $text('tokens') : null;
                $selectedTheme = $text('theme') === '' ? null : mb_substr($text('theme'), 0, 129);
                if (!$this->admin->isFresh() || !$this->csrf->isValid($text(CsrfTokens::FIELD))) {
                    $status = 403;
                    throw new TemplateException('theme_admin_denied');
                }
                $action = $text('action');
                $actions = ['draft', 'preview', 'stop', 'publish', 'import', 'update', 'export', 'rollback',
                    'install_official', 'activate', 'remove', 'settings'];
                if (!in_array($action, $actions, true)) {
                    throw new TemplateException('theme_action_invalid');
                }
                $this->audit->record($owner, 'admin.theme_' . $action . '_requested');
                switch ($text('action')) {
                    case 'draft':
                        $json = $text('tokens');
                        $tokens = strlen($json) <= 65536 ? json_decode($json, true, 16) : null;
                        if (!is_array($tokens)) {
                            throw new TemplateException('theme_tokens_invalid');
                        }
                        $this->builds->build($text('theme'), $tokens, $owner);
                        break;
                    case 'preview':
                        $this->presentation->preview($owner, $text('build'));
                        return InstallerPage::redirect($this->urls->generate(CoreRoutes::HOME));
                    case 'stop':
                        $this->presentation->stop();
                        break;
                    case 'publish':
                        if ($text('confirm') !== '1') {
                            throw new TemplateException('theme_action_invalid');
                        }
                        $this->builds->publish($owner, $text('build'));
                        $this->presentation->stop();
                        break;
                    case 'rollback':
                        if ($text('confirm') !== '1') {
                            throw new TemplateException('theme_action_invalid');
                        }
                        $this->builds->rollback($text('build'));
                        $this->presentation->stop();
                        break;
                    case 'import':
                        if ($text('trusted') !== '1') {
                            throw new TemplateException('theme_package_invalid');
                        }
                        $upload = $request->files->get('package');
                        if (!$upload instanceof UploadedFile || !$upload->isValid()) {
                            throw new TemplateException('theme_package_invalid');
                        }
                        $this->refreshActive($this->archive->import($upload->getPathname()), $owner);
                        break;
                    case 'install_official':
                        // Official catalog (beta.10): import the newest official theme that is not installed yet.
                        // It is not published; previewing and publishing it stay the administrator's decisions.
                        $theme = $text('theme');
                        $spec = PackageUpdates::OFFICIAL_THEMES[$theme] ?? null;
                        $present = in_array($theme, array_column($themes, 'id'), true);
                        $release = $spec === null || $present || $this->updates === null ? null
                            : $this->updates->available($spec, '0.0.0', PackageUpdates::themeAsset($theme));
                        $repository = $release === null ? null : PackageUpdates::repository($release['repository']);
                        if ($release === null || $repository === null || $this->downloader === null) {
                            throw new TemplateException('theme_update_unavailable');
                        }
                        try {
                            $file = $this->downloader->download(
                                $repository,
                                $release['tag'],
                                $release['asset'],
                                $release['bytes'],
                                4194304,
                            );
                        } catch (Throwable) {
                            throw new TemplateException('theme_update_download_failed');
                        }
                        try {
                            $this->archive->import($file);
                        } finally {
                            @unlink($file);
                        }
                        break;
                    case 'update':
                        // Panel update (2026-11-17): the theme's own repository, after the administrator confirmed.
                        $update = $this->updateFor($text('theme'));
                        $repository = $update === null ? null : PackageUpdates::repository($update['repository']);
                        $ready = $update !== null && $repository !== null && $this->downloader !== null;
                        if ($text('confirm') !== '1' || !$ready) {
                            throw new TemplateException('theme_update_unavailable');
                        }
                        try {
                            $file = $this->downloader->download(
                                $repository,
                                $update['tag'],
                                $update['asset'],
                                $update['bytes'],
                                4194304,
                            );
                        } catch (Throwable) {
                            throw new TemplateException('theme_update_download_failed');
                        }
                        try {
                            $this->refreshActive($this->archive->import($file), $owner);
                        } finally {
                            @unlink($file);
                        }
                        break;
                    case 'activate':
                        // beta.17 (owner: the default theme could not be chosen again): one step back to any
                        // installed theme, default included. Validated like a draft and published at once; a build
                        // with template warnings stays a draft and the review below explains why.
                        $theme = $text('theme');
                        $valid = array_column(array_filter(
                            $themes,
                            static fn(array $item): bool => $item['valid'] === true,
                        ), 'id');
                        if (!in_array($theme, $valid, true)) {
                            throw new TemplateException('theme_action_invalid');
                        }
                        $active = $this->builds->active();
                        $tokens = ($active['theme'] ?? null) === $theme && is_array($active['tokens'] ?? null)
                            ? $active['tokens'] : [];
                        $built = $this->builds->build($theme, $tokens, $owner);
                        if ($built['warnings'] !== 0) {
                            throw new TemplateException('theme_publish_incompatible');
                        }
                        $this->builds->publish($owner, $built['build']);
                        $this->presentation->stop();
                        break;
                    case 'remove':
                        if ($text('confirm') !== '1') {
                            throw new TemplateException('theme_action_invalid');
                        }
                        $this->archive->remove($text('theme'));
                        break;
                    case 'settings':
                        // Theme API 1.1: the published theme's declared settings (fresh admin + CSRF above).
                        $active = $this->builds->active();
                        $schema = $active['settings_schema'] ?? [];
                        $posted = $input['setting'] ?? [];
                        if ($schema === [] || $this->themeSettings === null || !is_array($posted)) {
                            throw new TemplateException('theme_action_invalid');
                        }
                        $this->themeSettings->save(
                            (string) $active['theme'],
                            ThemeSettingsSchema::clean($schema, $posted),
                            $owner,
                        );
                        break;
                    case 'export':
                        return new Response($this->archive->export($text('theme')), 200, [
                            'Content-Type' => 'application/zip',
                                'Content-Disposition' => 'attachment; filename="theme.zip"',
                            'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff',
                        ]);
                    default:
                        throw new TemplateException('theme_action_invalid');
                }
                $this->session->set('_theme_notice:' . $owner, true);
                return InstallerPage::redirect($this->urls->generate(CoreRoutes::ADMIN_THEMES));
            }
        } catch (TemplateException $failure) {
            if ($status === 200) {
                $status = 422;
            }
            $error = $this->translator->translate(match (strtok($failure->getMessage(), ':')) {
                'theme_contrast_failed' => 'admin.themes.contrast',
                'theme_draft_stale' => 'admin.themes.stale',
                'theme_publish_incompatible' => 'admin.themes.incompatible',
                'theme_identity_exists' => 'admin.themes.identity_exists',
                'theme_update_not_newer' => 'diagnostics.theme_update_not_newer',
                'theme_update_unavailable', 'theme_update_download_failed' => 'admin.updates.package_failed',
                'theme_remove_active' => 'admin.themes.remove_active',
                'theme_settings_invalid' => 'admin.themes.settings_invalid',
                default => 'admin.themes.invalid',
            });
        } catch (Throwable) {
            $status = 503;
            $error = $this->translator->translate('admin.themes.unavailable');
        }
        return new Response($this->views->render('admin/themes.twig', [
            'title' => $this->translator->translate('admin.themes.title'),
            'nav' => AdminNavigation::items($this->urls, $this->translator, CoreRoutes::ADMIN_THEMES),
            'action' => $this->urls->generate(CoreRoutes::ADMIN_THEMES),
            'active_build' => $status === 200 && $this->builds->hasPrevious() ? $this->builds->pointer() : null,
            'themes' => $themes, 'draft' => $draft, 'warnings' => $warnings, 'notice' => $notice === true,
            'tokens' => $tokensInput ?? json_encode(
                $draft['tokens'] ?? ThemeTokens::DEFAULTS,
                JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
            ),
            'selected_theme' => $selectedTheme ?? $draft['theme'] ?? 'default',
            'error' => $error, 'fresh' => $this->admin->isFresh(),
            'reauth_url' => $this->urls->generate(CoreRoutes::ADMIN_REAUTH),
            'csrf_field' => CsrfTokens::FIELD, 'csrf_token' => $this->csrf->token(),
            'actions' => ['draft' => 'draft', 'preview' => 'preview', 'stop' => 'stop', 'publish' => 'publish',
                'import' => 'import', 'update' => 'update', 'export' => 'export', 'rollback' => 'rollback',
                'install_official' => 'install_official', 'activate' => 'activate', 'remove' => 'remove',
                'settings' => 'settings'],
            'theme_settings' => $status === 200 ? $this->settingsForm() : [],
            'official' => $official,
            'default_theme' => 'default',
            'active_theme' => $status === 200 ? ($this->builds->active()['theme'] ?? 'default') : null,
        ]), $status, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * After a theme update (2026-11-17): when the updated theme is the live one, build it again with the live
     * token choices and publish it. A build with core-template warnings stays a draft for the administrator.
     */
    private function refreshActive(string $theme, int $owner): void
    {
        $active = $this->builds->active();
        if ($active === null || ($active['theme'] ?? null) !== $theme) {
            return;
        }

        $draft = $this->builds->build($theme, is_array($active['tokens'] ?? null) ? $active['tokens'] : [], $owner);
        if ($draft['warnings'] === 0) {
            $this->builds->publish($owner, $draft['build']);
        }
    }
}
