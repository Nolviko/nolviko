<?php

declare(strict_types=1);

namespace Nolviko\Modules\Admin\Http;

use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Http\InstallerPage;
use Nolviko\Core\Http\RouteHandler;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\UrlGenerator;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\Settings\SiteSettings;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Core\View\ThemeFeatures;
use Nolviko\Modules\Forums\Domain\ForumRepository;
use Nolviko\Modules\Forums\Domain\ForumRequestRejected;
use Nolviko\Modules\Forums\Domain\ForumType;
use Nolviko\Modules\Forums\Http\CommunityRequestHandler;
use Nolviko\Modules\Forums\Infrastructure\ForumRequests;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin → Forums → Community requests (2026-12-07, ADR-047): the queue (approve with an edited name and
 * description, or reject with a note) and the two settings. Reachable while the published theme offers the feature,
 * and afterwards as long as requests are still pending, so none is lost when the theme changes.
 */
final readonly class CommunityRequestsAdminHandler implements RouteHandler
{
    /** Reason code => message (full IDs for the catalog check). */
    private const MESSAGES = [
        'request_not_pending' => 'admin.requests.error.not_pending',
        'request_category_missing' => 'admin.requests.error.category',
        'request_name_taken' => 'forums.request.error.request_name_taken',
        'request_title_invalid' => 'forums.request.error.request_title_invalid',
        'request_too_long' => 'forums.request.error.request_too_long',
    ];

    public function __construct(
        private ForumRequests $requests,
        private ThemeFeatures $features,
        private ForumRepository $forums,
        private SiteSettings $settings,
        private RequestSubject $subjects,
        private AdminSession $admin,
        private CsrfTokens $csrf,
        private MessageTranslator $translator,
        private TemplateRenderer $views,
        private UrlGenerator $urls,
        private ErrorResponder $errors,
    ) {
    }

    public function handle(Request $request, array $parameters): Response
    {
        $active = $this->features->has(CommunityRequestHandler::FEATURE);
        if (!$active && $this->requests->pendingCount() === 0) {
            return $this->errors->notFound();
        }
        $self = $this->urls->generate(CoreRoutes::ADMIN_COMMUNITY_REQUESTS);
        $input = $request->request->all();
        $text = static fn(string $key): string => is_string($input[$key] ?? null) ? $input[$key] : '';

        if ($request->isMethod('POST')) {
            if (!$this->csrf->isValid($text(CsrfTokens::FIELD)) || !$this->admin->isFresh()) {
                return $this->page($active, $this->translator->translate('admin.requests.error.denied'), 403);
            }
            $adminId = (int) $this->subjects->userId($request);
            $id = (int) $text('id');
            try {
                match ($text('action')) {
                    'approve' => $this->requests->approve($adminId, $id, $text('title'), $text('description')),
                    'reject' => $this->requests->reject($adminId, $id, $text('note')),
                    'settings' => $this->settings->save([
                        'communities.category' => $text('category') === '' ? '0' : $text('category'),
                        'communities.monthly_limit' => $text('monthly_limit'),
                    ], [], $adminId),
                    default => throw new ForumRequestRejected('request_not_pending'),
                };
            } catch (ForumRequestRejected $refused) {
                return $this->page($active, $this->translator->translate(
                    self::MESSAGES[$refused->getMessage()] ?? 'admin.requests.error.not_pending',
                ), 422);
            } catch (\InvalidArgumentException) {
                return $this->page($active, $this->translator->translate('admin.requests.error.settings'), 422);
            }

            return InstallerPage::redirect($self);
        }

        return $this->page($active, null, 200);
    }

    private function page(bool $active, ?string $error, int $status): Response
    {
        $categories = [];
        foreach ($this->forums->all() as $forum) {
            if ($forum->type === ForumType::Category) {
                $categories[] = ['id' => (string) $forum->id, 'title' => $forum->title];
            }
        }

        return new Response($this->views->render('admin/community-requests.twig', [
            'title' => $this->translator->translate('admin.requests.title'),
            'nav' => AdminNavigation::items($this->urls, $this->translator, CoreRoutes::ADMIN_FORUMS),
            'action' => $this->urls->generate(CoreRoutes::ADMIN_COMMUNITY_REQUESTS),
            'csrf_field' => CsrfTokens::FIELD,
            'csrf_token' => $this->csrf->token(),
            'queue' => $this->requests->queue(),
            'dormant' => !$active,
            'categories' => $categories,
            'category' => (string) ($this->settings->get('communities.category') ?? '0'),
            'monthly_limit' => (string) ($this->settings->get('communities.monthly_limit')
                ?? SiteSettings::DEFAULTS['communities.monthly_limit']),
            'error' => $error,
            'actions' => ['approve' => 'approve', 'reject' => 'reject', 'settings' => 'settings'],
        ]), $status, ['Cache-Control' => 'no-store, private']);
    }
}
