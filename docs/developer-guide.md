# Developer guide

## Runtime boundaries

The application folder is self-contained. Production ships a no-development vendor tree, compiled assets and legal notices. Build tools, tests, private configuration and workspace evidence do not belong in a deployed ZIP. Use the pinned Composer lock; do not install development packages on the host.

Keep HTTP handlers thin. Put business policy in application/domain services, database-specific operations behind infrastructure adapters, and deferred side effects in the transactional outbox. Enforce current permissions on every list, search, download and direct link. Cache entries cannot authorize requests.

## Extensions

Extensions execute trusted server code; they are not sandboxed. Declare the supported API/version range, capabilities, routes, permission keys and migration requirements in the extension manifest. Validate compatibility before enabling. Do not patch core source or mutate global request state. Password re-authentication is the core baseline; TOTP and CAPTCHA belong to the separate plugin backlog.

Use the shipped extension manifest schema and the extension loader's compatibility checks as the executable reference. For an initial extension, start with a manifest that declares no routes or capabilities, validate it, then add one named route and its explicit permission check. Supply positive and denied-access tests before exposing content.

## Themes and translations

Use namespaced Twig overrides with the default theme as fallback. Keep autoescaping enabled and pass only supported view values. SafeHtml is reserved for content already processed by the trusted renderer. Use validated CSS tokens and the native draft/preview/publish flow; preview caches must remain private. Never accept arbitrary PHP from an administrator.

Store English message IDs and reference Turkish translations in catalogs. Use ICU parameters rather than concatenating user-facing sentences. Cover empty, error, success and long-text states. Verify keyboard focus, labels, reduced motion, mixed-direction content and small screens. Pseudo-RTL fixtures exercise layout; they are not a complete Arabic translation or a manual screen-reader certification.

## Schema and delivery

Add a new checksummed migration; never rewrite an applied one. Automatic upgrades accept expand-only operations and use maintenance, checked staging, frozen recovery and bounded work. Test upgrade from an actual prior archive in addition to fresh installation. Use isolated synthetic databases for destructive test setup and scale measurements.

SEO metadata is per request and participates in render-cache identity. Sitemaps use completed opaque generations, bounded primary-key batches and current guest visibility on every response. Do not cache an authorization result across permission-version changes or derive canonical origins from client-supplied hosts.

## Minimal manifests

A metadata-only extension can begin with this extension.json. It declares no executable providers, permissions, routes or migrations. The engine range describes the extension engine contract, not the beta ZIP version. Keep its directory identity consistent with the id.

```json
{
  "id": "example/hello",
  "name": "Example hello",
  "version": "1.0.0",
  "api": 1,
  "engine": "^1.0",
  "php": "~8.2.35 || ~8.3.36 || ~8.4.27 || ~8.5.12",
  "license": "MIT"
}
```

A child theme's theme.json can inherit all default templates and assets. Add overrides one at a time through the documented theme pipeline; this manifest alone does not execute PHP or modify the active theme.

```json
{
  "id": "example_theme",
  "parent": "default",
  "version": "1.0.0",
  "engine": 1,
  "minimum_php": "8.2.35",
  "assets": [],
  "slots": {},
  "upstream": {}
}
```

## Writing a theme (theme API 1.3)

A theme is a folder (shipped as a ZIP) under `themes/<id>/` with `theme.json`, optional `tokens.json`, Twig overrides
in `views/`, files in `assets/` and messages in `translations/`. Themes are trusted Twig, CSS and JavaScript; they never
contain PHP. Lobby (gaming) and Beacon (support help centre) are complete examples.

**theme.json.** Besides `id`, `parent`, `version`, `engine` (1), `minimum_php`, `assets` (CSS and JS inlined in every
page) and `upstream`, API 1.1 adds:

- `requires`: the Nolviko versions the theme supports, as a Composer constraint (`">=1.0.0-rc.4"`). A theme that needs
  a newer core does not build.
- `translations`: `["en", "tr"]` when the theme ships `translations/en.json` and `translations/tr.json`.
- `settings`: options shown under *Admin → Themes* for the published theme, at most 16:

```json
"settings": {
  "banner": {"type": "boolean", "default": true, "label": "theme.lobby.setting.banner"},
  "accent": {"type": "choice", "default": "red", "options": ["red", "blue"], "label": "theme.lobby.setting.accent"}
}
```

Types are `boolean`, `choice` (each option's label is `<label>.<option>`), `short_text` (80 characters) and `color`
(`#rrggbb`). Read a value in a template with `theme_setting('banner')`. A stored value that no longer fits (a removed
choice) reads as the default.

**Blocks.** Extend the core template and replace one block instead of copying the file:

```twig
{% extends '@core/components/post.twig' %}
{% block post_author %}<div class="post-side">…</div>{% endblock %}
```

Stable blocks (version 1): `layouts/page.twig` head, header, primary_nav, user_menu, content, sidebar (empty by
default), footer; `forums/index.twig` category, forum_row; `forums/show.twig` thread_row; `forums/discussions.twig`
discussion_row; `threads/show.twig` thread_header, thread_solution (empty, before the posts; 1.2), post_list; `components/post.twig` post_author, post_header,
post_body, post_footer. Renaming or removing one is a breaking change of the theme API.

**Files.** `assets/` may hold fonts (`.woff2`) and images (`.webp`, `.png`, `.jpg`, `.svg`), at most 512 KiB each
(text files 256 KiB, 300 files and 8 MiB per theme). SVG must be a plain drawing: no scripts, event handlers,
embedded documents, entities or references outside the file. In theme CSS use `url("files/hero.webp")`; in templates
use `theme_file('hero.webp')`. Files are served from `/theme-files/<sha256>.<ext>` and cached for a year. No other
`url()` is allowed in theme CSS.

**Translations.** Keys must start with `theme.<id>.` (at most 256 per file); Turkish falls back to English. Use them
with `t()` like core messages, with ICU parameters.

**Data helpers.** Read-only, scoped to what the viewer may see, and run only when a template calls them:
`upcoming_events(limit)` (calendar events: title, url, starts_on, ends_on, starts (a date for `format_date`), days_until; at most 5; events have dates, not
times), `online_members(limit)` (total, counted up to 20, and `more` when even more are online; members: username, url; members who hide their presence never appear;
guests see nobody when the site hides the online list), `forum_stats()` (threads, posts, members).

**Questions and answers (1.2).** In question forums (Admin -> Forums, "questions") members can accept an answer.
Themes can show it: thread rows in `forums/show.twig` and rows in `forums/discussions.twig` have `question` (the forum
is a question forum) and `solved` (it has a visible accepted answer); board-index forum rows have `solvedCount` (null
outside question forums the viewer can read). The thread page has `solution`: null, or `id`, `author`, `created_at`,
`html` (the rendered post, already safe), `url` (link to the post) and `on_page`. Two more helpers list threads from
forums the viewer can read, at most 10: `popular_threads(limit = 5, solved = false)` (most viewed; with `solved` only
solved questions) and `unanswered_threads(limit = 5)` (questions without a reply, newest first). Each item has title,
url, forum, forum_url, replies, views, solved and last_activity (a date or null).

```twig
{% block thread_solution %}{% if solution %}<aside class="answer">{{ solution.html }}
<a href="{{ solution.url }}">{{ t('theme.beacon.answer.go') }}</a></aside>{% endif %}{% endblock %}
```

**Theme features (1.3).** A theme can switch on core features that otherwise stay hidden, by listing them in
`theme.json`: `"features": ["community_requests"]`. They are on only while the theme is the site's published theme (not
in a preview, not for a member's own theme choice). Check one in a template with `theme_feature('community_requests')`.

`community_requests` lets members suggest new communities; administrators approve them under Admin -> Forums ->
Community requests, and approval opens an ordinary forum. `community_request_url()` is the "Suggest a community" page
for the current visitor, or null when they cannot use it:

```twig
{% if community_request_url() %}<a class="btn" href="{{ community_request_url() }}">{{ t('theme.hive.suggest') }}</a>{% endif %}
```
