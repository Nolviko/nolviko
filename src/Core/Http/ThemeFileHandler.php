<?php

declare(strict_types=1);

namespace Nolviko\Core\Http;

use Nolviko\Core\View\ThemeBuildStore;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/theme-files/<sha256>.<extension>` (theme API 1.1, 2026-12-06): a font or image of a built theme. The address is
 * the content hash, so the answer never changes and is cached for a year; no session, no cookies. SVG files are
 * additionally sandboxed: opened directly they cannot run scripts or load anything.
 */
final readonly class ThemeFileHandler implements RouteHandler
{
    public function __construct(private ThemeBuildStore $builds)
    {
    }

    public function handle(Request $request, array $parameters): Response
    {
        $file = $this->builds->servedFile(is_string($parameters['file'] ?? null) ? $parameters['file'] : '');
        if ($file === null) {
            return new Response('', Response::HTTP_NOT_FOUND, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $response = new Response($file['body'], Response::HTTP_OK, [
            'Content-Type' => $file['type'],
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPublic();
        $response->setMaxAge(31536000);
        $response->setImmutable();
        if ($file['type'] === 'image/svg+xml') {
            $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'");
        }

        return $response;
    }
}
