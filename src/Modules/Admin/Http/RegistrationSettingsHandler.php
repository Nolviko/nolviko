<?php

declare(strict_types=1);

namespace Nolviko\Modules\Admin\Http;

use InvalidArgumentException;
use Nolviko\Core\Config\RegistrationRules;
use Nolviko\Core\Http\InstallerPage;
use Nolviko\Core\Http\RouteHandler;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\UrlGenerator;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Session\Session;
use Nolviko\Core\Settings\SiteSettings;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * `/admin/registration` (M02.03a; editable since 2026-11-29, owner rule: every setting from the panel; `admin.access`
 * via AdminGuard): mode, challenge, minimum fill time and network limit, stored like Site settings (ADR-034) and in
 * effect on the next request. A setting that `config/local.php` sets wins and is shown read-only. The honeypot is
 * always on and no built-in option sends data to an outside service.
 */
final readonly class RegistrationSettingsHandler implements RouteHandler
{
    /**
     * @param RegistrationRules $local The rules from `config/local.php` alone (their non-default values are pinned).
     * @param RegistrationRules $effective The rules in effect (config, then stored values, then defaults).
     */
    public function __construct(
        private SiteSettings $settings,
        private RegistrationRules $local,
        private RequestSubject $subjects,
        private AdminSession $admin,
        private CsrfTokens $csrf,
        private Session $session,
        private MessageTranslator $translator,
        private TemplateRenderer $views,
        private RegistrationRules $effective,
        private UrlGenerator $urls,
    ) {
    }

    public function handle(Request $request, array $parameters): Response
    {
        $flash = '_registration_settings_notice:' . ($this->subjects->userId($request) ?? 0);
        $notice = $this->session->get($flash);
        $this->session->remove($flash);
        $pinned = $this->local->pinnedSettings();
        $input = $request->request->all();
        $submitted = [];
        $error = null;
        $status = 200;

        foreach (RegistrationRules::SETTING_KEYS as $key) {
            $raw = is_array($input['setting'] ?? null) ? ($input['setting'][$key] ?? null) : null;

            if (is_string($raw)) {
                $submitted[$key] = $raw;
            }
        }

        if ($request->isMethod('POST')) {
            $subject = $this->subjects->of($request);

            try {
                if (
                    !$this->csrf->isValid(is_string($input[CsrfTokens::FIELD] ?? null) ? $input[CsrfTokens::FIELD] : '')
                    || !$this->admin->isFresh() || $subject->userId === null || !$subject->allows('admin.access')
                ) {
                    [$status, $error] = [403, $this->translator->translate('admin.site.denied')];
                } else {
                    // save() writes one admin.settings_changed audit row and never writes a pinned key.
                    $changed = $this->settings->save($submitted, array_keys($pinned), $subject->userId);
                    $this->session->set($flash, $this->translator->translate(
                        $changed === 0 ? 'admin.groups.rules_unchanged' : 'admin.site.saved',
                    ));

                    return InstallerPage::redirect($this->urls->generate(CoreRoutes::ADMIN_REGISTRATION));
                }
            } catch (InvalidArgumentException $failure) {
                $key = substr($failure->getMessage(), strlen('setting_invalid:'));
                [$status, $error] = [422, $this->translator->translate('admin.site.invalid', [
                    'field' => $this->label($key),
                ])];
            } catch (Throwable) {
                [$status, $error] = [503, $this->translator->translate('admin.site.unavailable')];
            }
        }

        $html = $this->views->render('admin/registration.twig', [
            'title' => $this->translator->translate('admin.registration.title'),
            'nav' => AdminNavigation::items($this->urls, $this->translator, CoreRoutes::ADMIN_REGISTRATION),
            'action' => $this->urls->generate(CoreRoutes::ADMIN_REGISTRATION),
            'fields' => $this->fields($pinned, $status !== 200 ? $submitted : []),
            'error' => $error,
            'notice' => is_string($notice) ? $notice : null,
            'fresh' => $this->admin->isFresh(),
            'reauth_url' => $this->urls->generate(CoreRoutes::ADMIN_REAUTH),
            'csrf_field' => CsrfTokens::FIELD,
            'csrf_token' => $this->csrf->token(),
            'queue_url' => $this->urls->generate(CoreRoutes::MODERATION_QUEUE),
            'approval' => $this->effective->mode === RegistrationRules::APPROVAL,
        ]);

        return new Response($html, $status, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * @param array<string, string> $pinned
     * @param array<string, string> $rejected Values of a refused submission, shown again.
     * @return list<array<string, mixed>>
     */
    private function fields(array $pinned, array $rejected): array
    {
        $stored = $this->settings->values();
        $defaults = [
            'registration.mode' => RegistrationRules::VERIFY,
            'registration.challenge' => RegistrationRules::CHALLENGE_NONE,
            'registration.min_seconds' => (string) RegistrationRules::DEFAULT_MIN_SECONDS,
            'registration.ip_interval_seconds' => (string) RegistrationRules::DEFAULT_NETWORK_SECONDS,
        ];
        $fields = [];

        foreach (RegistrationRules::SETTING_KEYS as $key) {
            [$type, $limit] = SiteSettings::KEYS[$key];
            $hint = 'admin.site.hint.' . str_replace('.', '_', $key);
            $fields[] = [
                'key' => $key,
                'id' => 'setting-' . str_replace('.', '-', $key),
                'label' => $this->label($key),
                'hint' => $this->translator->has($hint) ? $this->translator->translate($hint) : '',
                'type' => $type,
                'value' => $pinned[$key] ?? $rejected[$key] ?? $stored[$key] ?? '',
                'options' => $type === 'enum' ? array_map(fn(string $option): array => [
                    'value' => $option,
                    'label' => $this->translator->translate(
                        $key === 'registration.challenge' ? 'admin.site.challenge' : 'admin.site.mode',
                        ['mode' => $option],
                    ),
                ], $limit) : [],
                'min' => $type === 'int' ? $limit[0] : null,
                'max' => $type === 'int' ? $limit[1] : null,
                'pinned' => isset($pinned[$key]),
                'default' => $defaults[$key],
            ];
        }

        return $fields;
    }

    private function label(string $key): string
    {
        $id = 'admin.site.field.' . str_replace('.', '_', $key);

        return $this->translator->has($id) ? $this->translator->translate($id) : $key;
    }
}
