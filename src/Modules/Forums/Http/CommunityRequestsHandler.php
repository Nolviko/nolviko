<?php

declare(strict_types=1);

namespace Nolviko\Modules\Forums\Http;

use Nolviko\Core\Http\ErrorResponder;
use Nolviko\Core\Http\InstallerPage;
use Nolviko\Core\Http\RouteHandler;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\UrlGenerator;
use Nolviko\Core\View\TemplateRenderer;
use Nolviko\Core\View\ThemeFeatures;
use Nolviko\Modules\Forums\Infrastructure\ForumRequests;
use Nolviko\Modules\Users\Http\RequestSubject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The member's own community requests (2026-12-07, ADR-047). It stays reachable while the member has any, even
 * after the theme stopped offering the feature, so notification links keep working; only the form goes away.
 */
final class CommunityRequestsHandler implements RouteHandler
{
    public function __construct(
        private readonly MessageTranslator $translator,
        private readonly TemplateRenderer $views,
        private readonly RequestSubject $subjects,
        private readonly ForumRequests $requests,
        private readonly ThemeFeatures $features,
        private readonly UrlGenerator $urls,
        private readonly ErrorResponder $errors,
    ) {
    }

    public function handle(Request $request, array $parameters): Response
    {
        $userId = $this->subjects->userId($request);
        $active = $this->features->has(CommunityRequestHandler::FEATURE);
        if ($userId === null) {
            return $active ? InstallerPage::redirect($this->urls->generate(CoreRoutes::LOGIN))
                : $this->errors->notFound();
        }
        $mine = $this->requests->mine($userId);
        if (!$active && $mine === []) {
            return $this->errors->notFound();
        }
        $subject = $this->subjects->of($request);

        $html = $this->views->render('communities/requests.twig', [
            'title' => $this->translator->translate('forums.request.mine'),
            'requests' => array_map(
                fn(array $row): array => array_replace($row, ['forum_url' => $row['forum_id'] === null
                ? null : $this->urls->generate(CoreRoutes::FORUM_SHOW, ['forum' => (string) $row['forum_id']])]),
                $mine
            ),
            'new_url' => $active && $subject->allows(ForumRequests::PERMISSION)
                ? $this->urls->generate(CoreRoutes::COMMUNITY_REQUEST) : null,
        ]);

        return new Response($html, Response::HTTP_OK, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-cache',
        ]);
    }
}
