<?php

declare(strict_types=1);

namespace Nolviko\Core\Extensions;

use Closure;
use Nolviko\Core\Locale\MessageTranslator;
use Nolviko\Core\Routing\CoreRoutes;
use Nolviko\Core\Routing\RouteDefinition;
use Nolviko\Core\View\ThemeSlots;
use Nolviko\Modules\Permissions\Domain\PermissionDefinition;

/** Per-build registrations, never global state. All registration keys belong to an enabled manifest. */
final class ExtensionRegistry
{
    /** @var array<string, array{definition: RouteDefinition, permission: string}> */
    public array $routes = [];

    /** @var array<string, PermissionDefinition> */
    public array $permissions = [];

    /** @var array<string, array<string, Closure>> */
    public array $subscribers = [];

    /** @var list<array{0: string, 1: string, 2: Closure, 3?: bool}> Slot, owner, renderer, cacheable (1.4.0). */
    public array $slots = [];

    /** @var array<string, list<string>> CSP directive => outside hosts (API 1.4.0, 2026-11-26). */
    public array $csp = [];

    /** @var list<array{0: int, 1: string, 2: Closure}> Main-menu filters: order, owner, filter (API 1.4.0). */
    public array $menus = [];

    /** @var array<string, string> Registration challenge service ID => extension ID (API 1.4.0). */
    public array $challenges = [];

    /** @var array<string, array<string, string>> */
    public array $messages = [];

    /** @var array<string, Closure(): array<int, string>> Extension ID => forum images (API 1.5.0, 2026-12-02). */
    public array $forumIcons = [];

    /** @var array<string, array{0: string, 1: Closure}> Extension ID => table prefix and task (API 1.5.0). */
    public array $tasks = [];

    /**
     * The home page's owner and source (API 1.5.0, 2026-12-03); the board index is then at `/forums/`.
     *
     * @var array{0: string, 1: Closure}|null The closure takes the Request and returns a Response or null.
     */
    public ?array $homePage = null;

    /** @var array<string, string> Second-factor provider (service ID) => extension ID (2026-11-15). */
    public array $factors = [];

    /** @var list<Closure(PageMeta): PageMeta> Search-engine metadata filters, in registration order (2026-11-15). */
    public array $pageMeta = [];

    /** @var list<Closure(string): string> robots.txt filters (2026-11-15). */
    public array $robots = [];

    /** @var list<Closure(): ?SitemapRules> (2026-11-15). */
    public array $sitemaps = [];

    /** @var list<Closure(\Symfony\Component\HttpFoundation\Request): ?\Symfony\Component\HttpFoundation\Response> */
    public array $notFound = [];

    /**
     * Address patterns for core routes (2026-11-15): route => ['path' => new path, 'aliases' => older paths].
     *
     * @var array<string, array{path: string, aliases: list<string>}>
     */
    public array $routePatterns = [];

    /** @var array<string, string> Extension ID => route name of its settings page in the admin area. */
    public array $adminPages = [];

    /** @var array<string, string> Identity provider (service ID) => extension ID (2026-11-15). */
    public array $identities = [];

    /** @var (Closure(string): mixed)|null Set once the container is built (ExtensionContext::lazy()). */
    public ?Closure $resolver = null;

    public function __construct(
        public readonly BeforeHooks $before = new BeforeHooks(),
    ) {
    }

    /** Where the board index is: the home page, or `/forums/` while an extension provides the home page. */
    public function boardRoute(): string
    {
        return $this->homePage === null ? CoreRoutes::HOME : CoreRoutes::FORUM_INDEX;
    }

    public function applySlots(ThemeSlots $slots): ThemeSlots
    {
        foreach ($this->slots as $entry) {
            $slots->add($entry[0], 1, str_replace('/', '.', $entry[1]), $entry[2], $entry[3] ?? false);
        }
        foreach ($this->forumIcons as $icons) {
            $slots->addForumIcons($icons);
        }
        $menus = $this->menus;
        usort($menus, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($menus as [, $owner, $filter]) {
            $slots->addMenu(str_replace('/', '.', $owner), $filter);
        }

        return $slots;
    }

    public function translator(MessageTranslator $core): MessageTranslator
    {
        return new ExtensionTranslator($core, $this->messages);
    }

    /** @return list<RouteDefinition> */
    public function definitions(): array
    {
        return array_map(static fn(array $route): RouteDefinition => $route['definition'], array_values($this->routes));
    }
}
