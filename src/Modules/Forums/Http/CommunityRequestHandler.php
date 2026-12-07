<?php

declare(strict_types=1);

namespace Nolviko\Modules\Forums\Http;

use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Http\InstallerPage;
use Nolviko\Core\Http\RouteHandler;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\UrlGenerator;
use Nolviko\Core\Session\CsrfTokens;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Core\View\ThemeFeatures;
use Nolviko\Modules\Forums\Domain\ForumRequestRejected;
use Nolviko\Modules\Forums\Infrastructure\ForumRequests;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Suggest a community" (2026-12-07, ADR-047): the member form. It exists only while the site's published theme
 * switches the feature on; guests are sent to the login page.
 */
final class CommunityRequestHandler implements RouteHandler
{
    public const FEATURE = 'community_requests';

    /** Reason code => message (full IDs, so the catalog check sees them). */
    private const MESSAGES = [
        'request_not_allowed' => 'forums.request.error.request_not_allowed',
        'request_pending_exists' => 'forums.request.error.request_pending_exists',
        'request_limit' => 'forums.request.error.request_limit',
        'request_name_taken' => 'forums.request.error.request_name_taken',
        'request_title_invalid' => 'forums.request.error.request_title_invalid',
        'request_too_long' => 'forums.request.error.request_too_long',
    ];

    private const STATUS = [
        'request_not_allowed' => Response::HTTP_FORBIDDEN,
        'request_limit' => Response::HTTP_TOO_MANY_REQUESTS,
    ];

    public function __construct(
        private readonly MessageTranslator $translator,
        private readonly TemplateRenderer $views,
        private readonly RequestSubject $subjects,
        private readonly ForumRequests $requests,
        private readonly ThemeFeatures $features,
        private readonly UrlGenerator $urls,
        private readonly ErrorResponder $errors,
        private readonly CsrfTokens $csrf,
    ) {
    }

    public function handle(Request $request, array $parameters): Response
    {
        if (!$this->features->has(self::FEATURE)) {
            return $this->errors->notFound();
        }
        if ($this->subjects->userId($request) === null) {
            return InstallerPage::redirect($this->urls->generate(CoreRoutes::LOGIN));
        }
        $subject = $this->subjects->of($request);
        $input = ['title' => '', 'description' => '', 'reason' => ''];
        foreach (array_keys($input) as $field) {
            $value = $request->request->all()[$field] ?? '';
            $input[$field] = is_string($value) ? $value : '';
        }

        if (!$request->isMethod('POST')) {
            return $this->page($input, null);
        }
        try {
            $this->requests->submit($subject, $input['title'], $input['description'], $input['reason']);
        } catch (ForumRequestRejected $refused) {
            return $this->page($input, $refused->getMessage());
        }

        return InstallerPage::redirect($this->urls->generate(CoreRoutes::COMMUNITY_REQUESTS));
    }

    /** @param array{title: string, description: string, reason: string} $input */
    private function page(array $input, ?string $error): Response
    {
        $html = $this->views->render('communities/request.twig', [
            'title' => $this->translator->translate('forums.request.title'),
            'name' => $input['title'],
            'description' => $input['description'],
            'reason' => $input['reason'],
            'action' => $this->urls->generate(CoreRoutes::COMMUNITY_REQUEST),
            'mine_url' => $this->urls->generate(CoreRoutes::COMMUNITY_REQUESTS),
            'csrf_field' => CsrfTokens::FIELD,
            'csrf_token' => $this->csrf->token(),
            'max_description' => ForumRequests::MAX_DESCRIPTION,
            'max_reason' => ForumRequests::MAX_REASON,
            'error' => $error === null ? null
                : $this->translator->translate(self::MESSAGES[$error] ?? 'forums.request.error.request_not_allowed'),
        ]);

        return new Response($html, $error === null ? Response::HTTP_OK
            : self::STATUS[$error] ?? Response::HTTP_UNPROCESSABLE_ENTITY, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
    }
}
