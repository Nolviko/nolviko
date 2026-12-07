# Nolviko

**A modern, self-hosted forum that runs on ordinary shared hosting.**
Upload a folder, open your site, follow the installer — no Composer, Node, cron, Redis or shell access needed.

[Website](https://nolviko.com) · [Download](https://nolviko.com/download) ·
[Extensions and themes](https://nolviko.com/extensions) · [Community forum](https://community.nolviko.com) ·
[Releases](https://github.com/Nolviko/nolviko/releases)

> **Status: release candidate (1.0.0-rc.4).** The current version is on the
> [releases page](https://github.com/Nolviko/nolviko/releases) and at the bottom of every admin page.
> Feature-complete for everyday communities and tested on MySQL, MariaDB and PostgreSQL. Keep backups and read the
> [known limitations](#known-limitations).

---

## Why Nolviko

- **Shared hosting first.** Plain PHP and a database. Works from a subfolder or the document root, within
  `memory_limit=128M` and `max_execution_time=30`. Long jobs (installs, updates, imports) run in small,
  resumable steps.
- **Safe updates from the admin panel.** Signed release packages, a verified backup before every update,
  maintenance mode and journaled steps that resume after an interruption.
- **Secure by default.** Prepared SQL everywhere, CSRF on every change, strict Content Security Policy with nonces,
  escaping by default, Argon2id passwords, rate limits, privacy-friendly IP storage.
- **Yours to shape.** Themes with design tokens, light and dark mode and live preview; extensions with a typed,
  namespaced API.
- **Multilingual.** English and Turkish included, right-to-left layouts supported, every string translatable.

## Features

**Discussions**
- Categories, forums and sub-forums with per-group and per-forum permissions
- Readable addresses in the XenForo style (`/threads/my-topic.123/`, `/forums/news.4/`, `/members/name.5/`);
  older addresses redirect permanently. Numbered pages, sticky and locked threads
- BBCode editor with preview, quotes and multi-quote, @mentions, image and video embeds (click to load)
- Reactions, polls, question-and-answer forums with accepted answers, thread prefixes and tags
- Bookmarks, unread tracking, notifications, private conversations
- Edit history, member profiles with custom fields, ranks and badges
- Optional media gallery and image uploads in posts (both off by default)
- Site name and logo, member list and who is online for guests (each with a switch), all set in the admin panel
- Search, RSS and Atom feeds

**Moderation and administration**
- Moderation queue, reports, hide/delete/restore, move, split and merge
- Warnings, temporary or permanent bans, IP, range and email bans, every action audited
- Anti-spam without third-party services: honeypot, proof-of-work challenge, link and first-post rules
- Searchable settings, group and permission editor, member management; every setting lives in the admin panel
- Optional background worker and Redis cache for larger sites (never required)

**Platform**
- Search-engine ready: canonical addresses, sitemaps, Open Graph, structured data, IndexNow
- Read-only REST API and signed webhooks
- Importers for SMF 2.1, MyBB 1.8 and phpBB 3.3 (with the Importer extension), with redirects from old addresses
- Privacy tools: data export and account deletion

## Official extensions and themes

These are **not** part of the default install. Install them with one click under
*Admin → Extensions → Official extensions* or *Admin → Themes*, or upload the ZIP from their GitHub release.
Each has screenshots on [nolviko.com/extensions](https://nolviko.com/extensions) and its own source repository.

| Package | What it does |
|---|---|
| [Two-step verification (TOTP)](https://github.com/Nolviko/extension-totp) | Authenticator-app codes, QR setup, single-use recovery codes, group enforcement |
| [Sign in with Google](https://github.com/Nolviko/extension-google-auth) | Sign up and sign in with a Google account, set up entirely from the admin panel |
| [Advanced SEO](https://github.com/Nolviko/extension-seo) | Address patterns, title and description templates, per-page settings, sitemap and robots.txt control, redirect manager |
| [Analytics](https://github.com/Nolviko/extension-analytics) | The forum's own visitor statistics, without cookies or outside services |
| [Google Analytics](https://github.com/Nolviko/extension-google-analytics) | The GA4 tag on every page, set up from the admin panel |
| [Ads](https://github.com/Nolviko/extension-ads) | Ads in fixed places, AdSense support and an ads.txt editor |
| [CAPTCHA](https://github.com/Nolviko/extension-captcha) | Cloudflare Turnstile, hCaptcha or reCAPTCHA on the registration form |
| [Menu editor](https://github.com/Nolviko/extension-menu) | Rename, hide and reorder the main menu, add links and dropdowns |
| [Pages](https://github.com/Nolviko/extension-pages) | Content pages such as rules or about us, with a Pages menu |
| [Importer](https://github.com/Nolviko/extension-importer) | Move a forum from SMF, MyBB or phpBB |
| [Forum icons](https://github.com/Nolviko/extension-forum-icons) | An image for each forum on the board index |
| [Portal and blog](https://github.com/Nolviko/extension-portal) | A news portal or blog as the home page, made of the threads of chosen forums |
| [Resources](https://github.com/Nolviko/extension-resources) | Members share free files or link to their own shop, with versions and reviews |
| [Newsletter](https://github.com/Nolviko/extension-newsletter) | Mail to all members or chosen groups, sent in the background, with an unsubscribe link |
| [Points and ranking](https://github.com/Nolviko/extension-points) | Points for activity on profiles and in a ranking; no currency |
| [Anti-spam](https://github.com/Nolviko/extension-antispam) | StopForumSpam and Akismet checks at registration |
| [Cookie consent](https://github.com/Nolviko/extension-cookies) | A consent banner connected to Google Consent Mode v2 |
| [Similar threads](https://github.com/Nolviko/extension-similar) | Related threads at the end of a thread page |
| [Lumen](https://github.com/Nolviko/theme-lumen) theme | Light, airy and modern |
| [Kolaj](https://github.com/Nolviko/theme-kolaj) theme | Bold and colourful |
| [Lobby](https://github.com/Nolviko/theme-lobby) theme | Gaming communities: event banner, forum tiles, player cards |
| [Beacon](https://github.com/Nolviko/theme-beacon) theme | Support and help centres: search first, solved answers up front |
| [Agora](https://github.com/Nolviko/theme-agora) theme | Discussion-first feed of cards |
| [Hive](https://github.com/Nolviko/theme-hive) theme | Discussion feed with a community menu; members suggest communities |

The newest extensions need Nolviko 1.0.0-rc.3 or later and the newest themes 1.0.0-rc.4 or later; the installer
checks the version of every package.

## Requirements

| | |
|---|---|
| **PHP** | 8.2, 8.3, 8.4 or 8.5 (at least 8.2.35 / 8.3.36 / 8.4.27 / 8.5.12), `memory_limit` 128M or more |
| **PHP extensions** | pdo plus your database driver, intl, mbstring, json, openssl, fileinfo, session, sodium, zip, gd |
| **Database** | MySQL 8.0+, MariaDB 10.6+ or PostgreSQL 14–18 ([compatibility table](docs/compatibility.md)) |
| **Web server** | Apache or LiteSpeed with `.htaccess` (`AllowOverride All`, mod_rewrite), or nginx with PHP-FPM and `public/` as the document root ([web server guide](docs/web-servers.md)) |

The installer checks all of these and explains anything missing.

## Installation

1. Download the release ZIP and upload its contents to your hosting account
   (or upload the ZIP and extract it with your hosting file manager).
2. **Recommended:** point your domain's document root at the `public/` folder.
   If your host only serves the uploaded folder, that works too: the included `.htaccess` files serve
   `public/` and keep every private folder closed.
3. Make sure `storage/` and `config/` are writable by the web server.
4. Create an empty database and a database user in your hosting panel.
5. Open your site in a browser. The installer checks the server, connects to the database, creates the tables,
   sets up mail and your administrator account, then locks itself.

The installer writes your settings to `config/local.php`. That file holds your database password and the site's
secret key: it is never served over the web, and you should keep a private copy of it.

## Updating

Use *Admin → Updates*. Nolviko verifies the package signature, checks compatibility, takes and verifies a
backup, switches to maintenance mode, replaces the files, applies database changes and checks that the new version
works before it opens the site again. If a step is interrupted, the next visit continues from where it stopped;
if it fails, the site stays in maintenance with a recovery page.

Every update only adds tables, columns and indexes; it never changes or deletes your data. Keep your own backup
as well, especially on large sites.

## Documentation

- [Administrator guide](docs/admin-guide.md): installation, settings, moderation, updates, backups
- [Operations](docs/operations.md): hosting, performance, optional worker and Redis, troubleshooting
- [Developer guide](docs/developer-guide.md): architecture, extensions, themes, tests

## Development

This folder is the whole product. `vendor/` is committed and contains **production dependencies only**, so a
copy of the folder runs as is. Never install development packages into it.

Local environment with Docker:

```bash
cp .env.example .env    # then set DB_PASSWORD and DB_ROOT_PASSWORD
docker compose up -d --build --wait
```

Open <http://localhost:8080>.

Tools and tests use a separate vendor directory built from the same lock file:

```bash
COMPOSER_VENDOR_DIR=../dev-vendor composer install
php ../dev-vendor/bin/phpcs --standard=phpcs.xml.dist
php ../dev-vendor/bin/phpunit --testsuite Unit,Contract
php ../dev-vendor/bin/phpunit --testsuite Performance
```

Integration tests need a disposable database (`FORUM_TEST_DB_*` environment variables); they refuse to run
against an installed forum. After changing dependencies, refresh the production vendor with
`composer install --no-dev --optimize-autoloader` and commit it.

Code style is PSR-12 with the project rules in `phpcs.xml.dist`. User-visible text always goes through
translation keys (`translations/en` first, then `translations/tr`).

**Stack:** PHP 8.4 · Symfony HttpFoundation, Routing and Translation 7.4 · Doctrine DBAL 4.5 (no ORM) · Twig 3 ·
PHPUnit 12.

## Known limitations

- Release candidate: test on a copy of your community before moving a large forum.
- Accessibility has automated checks; a full screen-reader review is still in progress.
- Importers support SMF 2.1, MyBB 1.8 and phpBB 3.3 only.
- Release packages are signed; the official publisher key ships with every release
  (`config/release-trust.json`), so *Admin → Updates* trusts official updates without setup.

## Security

Please report security problems privately, never in a public issue or a forum thread: use
[Report a vulnerability](https://github.com/Nolviko/nolviko/security/advisories/new) on GitHub. Only the maintainers
see the report. Include the version, a description and steps to reproduce. You will get an answer before any public
disclosure.

## License

Nolviko is released under the [Apache License 2.0](LICENSE). Bundled third-party packages keep their own
licenses; see [NOTICE](NOTICE) and [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
