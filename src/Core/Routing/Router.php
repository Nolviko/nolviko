<?php

declare(strict_types=1);

namespace Nolviko\Core\Routing;

use Closure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\RequestContext;

/**
 * Matches requests against compiled routes and generates URLs from the same tables.
 *
 * Symfony routing types stay behind this class and the Kernel (ADR-005 adapter boundary).
 */
final class Router implements UrlGenerator
{
    private const REDIRECTABLE_METHODS = ['GET', 'HEAD'];

    private readonly CompiledUrlMatcher $matcher;

    private readonly CompiledUrlGenerator $generator;

    /** @var array<int, string>|null */
    private ?array $slugs = null;

    /**
     * @param array<string, list<string>> $dropped Parameters a moved route no longer has (RoutePatterns): callers
     *     may still pass them, and they must not turn into a query string.
     * @param (Closure(): array<int, string>)|null $forumSlugs Forum ID => slug, so a forum link needs only the ID.
     */
    public function __construct(
        CompiledRoutes $routes,
        private readonly RequestContext $context = new RequestContext(),
        private readonly array $dropped = [],
        private readonly ?Closure $forumSlugs = null,
    ) {
        $this->matcher = new CompiledUrlMatcher($routes->matcher, $this->context);
        $this->generator = new CompiledUrlGenerator($routes->generator, $this->context);
    }

    /**
     * @return array<string, mixed> Route attributes, including `_route`.
     *
     * @throws MalformedPathException
     * @throws CanonicalRedirectException When only the canonical form of a GET/HEAD path matches.
     * @throws ResourceNotFoundException
     * @throws MethodNotAllowedException
     */
    public function match(Request $request): array
    {
        $this->context->fromRequest($request);
        $path = $request->getPathInfo();
        PathPolicy::assertWellFormed($path);

        try {
            return $this->matcher->match($path);
        } catch (ResourceNotFoundException $notFound) {
            throw $this->canonicalRedirect($request, $path) ?? $notFound;
        }
    }

    public function generate(string $name, array $parameters = []): string
    {
        // The old `/community/{section}` name still works for callers; moved sections have their own address.
        if ($name === CoreRoutes::COMMUNITY && isset(CoreRoutes::COMMUNITY_SECTIONS[$parameters['section'] ?? ''])) {
            $name = CoreRoutes::COMMUNITY_SECTIONS[$parameters['section']];
            unset($parameters['section']);
        }

        if (
            $name === CoreRoutes::FORUM_SHOW && !isset($parameters['slug'])
            && !in_array('slug', $this->dropped[$name] ?? [], true)
        ) {
            $this->slugs ??= $this->forumSlugs === null ? [] : ($this->forumSlugs)();
            $slug = $this->slugs[(int) ($parameters['forum'] ?? 0)] ?? null;

            if ($slug === null) {
                // Its page answers with a 301 to the address with the slug.
                return $this->generator->generate(CoreRoutes::FORUM_ID, $parameters);
            }

            $parameters['slug'] = $slug;
        }

        if (isset($this->dropped[$name])) {
            $parameters = array_diff_key($parameters, array_flip($this->dropped[$name]));
        }

        return $this->generator->generate($name, $parameters);
    }

    private function canonicalRedirect(Request $request, string $path): ?CanonicalRedirectException
    {
        $canonical = PathPolicy::canonical($path);

        if (!in_array($request->getMethod(), self::REDIRECTABLE_METHODS, true)) {
            return null;
        }

        foreach (array_diff([$canonical, rtrim($canonical, '/') . '/'], [$path]) as $candidate) {
            try {
                $this->matcher->match($candidate);
            } catch (ResourceNotFoundException | MethodNotAllowedException) {
                continue;
            }

            $query = $request->getQueryString();
            $location = $request->getBaseUrl() . $candidate . ($query === null ? '' : '?' . $query);

            return new CanonicalRedirectException($location);
        }

        return null;
    }
}
